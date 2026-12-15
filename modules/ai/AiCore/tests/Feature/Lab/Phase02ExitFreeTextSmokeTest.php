<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Lab;

use AiCore\Application\Observations\LearningHumanHandoff;
use AiCore\Contracts\Observations\HumanHandoffRepositoryPort;
use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Infrastructure\Journey\DatabaseTextJourneyRecovery;
use AiCore\Infrastructure\Observations\DatabaseHumanHandoffRepository;
use AiCore\Infrastructure\Run\UnmeteredPaymentGuard;
use AiCore\Presentation\Console\TutorLabRunCommand;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

final class Phase02ExitFreeTextSmokeTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_s01_free_dialogue_survives_reload_without_a_paid_intent(): void
    {
        self::assertSame('pgsql', DB::connection()->getDriverName());
        self::assertInstanceOf(UnmeteredPaymentGuard::class, app(PaymentGuardPort::class));
        $id = static fn (string $label): string => Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:tutor-lab:42:'.$label)->toString();
        $school = $id('A');
        $student = $id('L1');
        $teacher = $id('T1');
        $action = 'observation.prepare_handoff:'.$teacher.':educational.teacher_assistance';
        config([
            'aicore.real_adapters.text_journey_recovery' => true,
            'aicore.real_adapters.observation_decision_authority' => true,
            'aicore.text_grants' => [$school => [$student => [$action => [$student => [
                'revision' => 1, 'expires_at' => time() + 300, 'legal_hold' => false,
            ]]]]],
        ]);

        self::assertSame(0, Artisan::call(TutorLabRunCommand::NAME, [
            '--scenario' => 'S01', '--env' => 'L2', '--seed' => '42',
        ]));
        $run = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($run);
        self::assertIsArray($run['adapter_bindings']);
        self::assertSame('stub', $run['adapter_bindings']['demo.fixed']);
        self::assertSame('real', $run['adapter_bindings']['PaymentGuardPort']);
        self::assertSame('real', $run['adapter_bindings']['TextJourneyRecoveryPort']);
        self::assertSame([
            'deliveries' => 2, 'turns' => 2, 'provider_calls' => 2, 'responses' => 2, 'visible_messages' => 4, 'debits' => 0,
        ], $run['counters']);

        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($id, $school, $student, $teacher): void {
            $stored = app(DatabaseTextJourneyRecovery::class)->latest($school, ['tutor-lab', 'S01', 42]);
            self::assertNotNull($stored);
            self::assertIsArray($stored['turns']);
            self::assertIsArray($stored['calls']);
            self::assertIsArray($stored['messages']);
            self::assertSame(['published', 'published'], array_column($stored['turns'], 'status'));
            self::assertSame(['demo.fixed', 'demo.fixed'], array_column($stored['calls'], 'provider'));
            self::assertSame([$id('O1'), $id('O2')], array_column($stored['calls'], 'operation'));
            self::assertSame(['M1', 'R1', 'M2', 'R2'], array_keys($stored['messages']));
            self::assertSame(TutorLabRunCommand::DIALOGUE, array_values($stored['messages']));

            // Probe the real handoff store separately. S01 never dispatches anything to a teacher.
            $repository = app(HumanHandoffRepositoryPort::class);
            self::assertInstanceOf(DatabaseHumanHandoffRepository::class, $repository);
            $handoff = app(LearningHumanHandoff::class);
            $preview = $handoff->prepareHandoff([
                'handoff_key' => $id('preview'), 'session_id' => $id('S1'), 'source_conversation_ref' => $id('C1'),
                'school_id' => $school, 'actor_id' => $student, 'student_id' => $student, 'recipient_id' => $teacher,
                'goal' => 'Равные части', 'progress' => 'Две попытки', 'problem' => 'Сложение дробей',
                'materials' => ['A7:2'], 'next_step' => 'Сравнить шестые доли',
            ]);
            $scope = 'school:'.$school;
            $saved = $repository->find($scope, $id('preview'));
            self::assertSame('prepared', $saved['state']);
            self::assertSame($preview['summary'], $saved['summary']);
            self::assertFalse($saved['billing_captured']);
            self::assertSame('cancelled', $handoff->cancelPreparedHandoff($student, $id('preview'), $scope)['state']);
            self::assertSame(0, AiRunIntent::query()->where('ai_run_intents.school_id', $school)->count());
        });
    }
}
