<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Lab\TutorLabRunManifest;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Contracts\MaterialPassageRead;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\MaterialPassageStatus;
use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Infrastructure\Run\UnmeteredPaymentGuard;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableTextJourneyRecovery;
use AiCore\Presentation\Console\TutorLabRunCommand;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\CallContext;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application as Console;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;

final class TutorLabManifestAndScenariosUnitTest extends TestCase
{
    private function command(string $configured = 'testing', string $detected = 'L2', ?MaterialPassageReader $reader = null): CommandTester
    {
        $previous = Container::getInstance();
        try {
            $app = new Application;
            $app->instance('config', new Repository(['app' => ['env' => $configured]]));
            $app->instance('env', $detected);
            $app->bind(PaymentGuardPort::class, UnmeteredPaymentGuard::class);
            $app->bind(TextJourneyRecoveryPort::class, UnavailableTextJourneyRecovery::class);
            if ($reader !== null) {
                $tenant = $this->createStub(TenantContext::class);
                $tenant->method('runFor')->willReturnCallback(static fn (TenantKey $key, callable $run) => $run());
                $app->instance(TenantContext::class, $tenant);
                $app->instance(CallContext::class, new CallContext(CallContext::uuid(), CallContext::uuid(),
                    ['type' => 'school', 'owner' => 'content', 'id' => null, 'purpose' => 'passages.read']));
                $app->bind(MaterialPassageReader::class, static fn () => $reader);
            }
            $command = new TutorLabRunCommand;
            $command->setLaravel($app);
            $console = new Console;
            $console->getDefinition()->addOption(new InputOption('env', null, InputOption::VALUE_OPTIONAL));
            $command->setApplication($console);

            return new CommandTester($command);
        } finally {
            Container::setInstance($previous);
        }
    }

    /** @return iterable<string, array{int,int,int,int,int,string}> */
    public static function scenarios(): iterable
    {
        yield 'S01' => [2, 2, 2, 2, 4, 'history_order'];
        yield 'S02' => [3, 1, 1, 1, 2, 'restart_replay'];
        yield 'S03' => [4, 1, 1, 1, 2, 'input_conflict'];
        yield 'S04' => [2, 2, 1, 0, 2, 'before_publish'];
        yield 'S05' => [4, 1, 1, 1, 2, 'denied_B_L1'];
        yield 'S06' => [2, 1, 1, 1, 2, 'reconciliation_required'];
        yield 'S07' => [2, 1, 1, 1, 2, 'lost_ack_reconciled'];
        yield 'S10' => [3, 2, 2, 1, 3, 'regeneration_fenced'];
        yield 'S11' => [2, 2, 2, 0, 2, 'solution_blocked_O2'];
        yield 'S17' => [2, 2, 2, 2, 4, 'successor_admitted'];
    }

    #[DataProvider('scenarios')]
    public function test_replayable_free_scenarios(int $deliveries, int $turns, int $calls, int $responses,
        int $messages, string $check): void
    {
        $scenario = $this->dataName();
        $command = $this->command();
        $args = ['--scenario' => $scenario, '--env' => 'L2', '--seed' => '42'];
        self::assertSame(0, $command->execute($args));
        $json = $command->getDisplay();
        self::assertSame(0, $command->execute($args));
        self::assertSame($json, $command->getDisplay());
        self::assertStringNotContainsString('only-B', $json);
        self::assertStringNotContainsString('5/6', $json);
        $run = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($run);
        self::assertIsArray($run['adapter_bindings']);
        self::assertIsArray($run['checks']);
        self::assertSame('tutor_lab_run_manifest.v1', $run['schema']);
        self::assertSame([$scenario, 42, 'P2', 'L2'], [
            $run['scenario_id'], $run['seed'], $run['profile_revision'], $run['test_environment'],
        ]);
        self::assertSame('real', $run['adapter_bindings']['PaymentGuardPort']);
        self::assertSame('unavailable', $run['adapter_bindings']['HumanHandoffRepositoryPort']);
        foreach (['demo.fixed', 'ModelPort', 'MaterialPassageReader', 'TextJourneyRecoveryPort',
            'TextLearningJourneyPort', 'AssistantTranscriptBridgePort'] as $port) {
            self::assertSame('stub', $run['adapter_bindings'][$port]);
        }
        self::assertSame([
            'deliveries' => $deliveries, 'turns' => $turns, 'provider_calls' => $calls,
            'responses' => $responses, 'visible_messages' => $messages, 'debits' => 0,
        ], $run['counters']);
        self::assertContains($check, $run['checks']);
        self::assertSame($scenario === 'S04' ? ['A7:2@before_send', 'A7:2@before_publish'] : [], $run['revocations']);
    }

    public function test_level_is_independent_of_teacher_profile_and_invalid_input_fails_closed(): void
    {
        $command = $this->command('local', 'local');
        foreach (['L0', 'L1'] as $level) {
            self::assertSame(0, $command->execute(['--env' => $level]));
            $run = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($run);
            self::assertSame([$level, 'P2'], [$run['test_environment'], $run['profile_revision']]);
        }
        foreach ([['--env' => 'P2'], ['--scenario' => 'S08'], ['--seed' => '42x']] as $invalid) {
            self::assertSame(2, $command->execute($invalid));
        }
    }

    public function test_production_cannot_be_overridden_by_the_global_environment_option(): void
    {
        foreach ([['production', 'L2'], ['production', 'local'], ['testing', 'production'], ['staging', 'L2']] as [$config, $env]) {
            $command = $this->command($config, $env);
            self::assertSame(1, $command->execute(['--env' => 'L2']));
            self::assertStringContainsString('TUTOR_LAB_FORBIDDEN_IN_PRODUCTION', $command->getDisplay());
            self::assertStringNotContainsString('adapter_bindings', $command->getDisplay());
        }
    }

    public function test_history_rechecks_the_pinned_section_after_lost_ack(): void
    {
        $reader = $this->createMock(MaterialPassageReader::class);
        $available = new MaterialPassageRead(MaterialPassageStatus::Available, [
            'entry_id' => 'A7', 'topic_id' => 'fractions', 'version' => 1, 'material_revision' => 7,
            'publication_basis_id' => 'basis', 'source_id' => 'source', 'section_index' => 2,
            'text' => 'Равные части', 'section_hash' => 'sha-256:'.hash('sha256', 'Равные части'),
            'observed_at' => '2026-12-14T00:00:00Z', 'rights' => ['decision' => 'allowed', 'actor_id' => 'L1',
                'school_id' => 'A', 'class_id' => 'class', 'purpose' => 'lesson.read', 'audience_proof' => 'proof'],
        ]);
        $reader->expects(self::exactly(4))->method('read')
            ->with(self::anything(), self::anything(), self::anything(), self::anything(), 2, 7)
            ->willReturn($available, $available, $available, new MaterialPassageRead(MaterialPassageStatus::Withdrawn, null));
        $command = $this->command(reader: $reader);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('TEXT_MATERIAL_REVOKED');
        $command->execute(['--scenario' => 'S07', '--env' => 'L1']);
    }

    public function test_manifest_refuses_ambiguous_substitutions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TUTOR_LAB_INVALID_BINDING');
        new TutorLabRunManifest('S01', 42, 'P2', 'L2', ['ModelPort' => 'implicit'], [], []);
    }
}
