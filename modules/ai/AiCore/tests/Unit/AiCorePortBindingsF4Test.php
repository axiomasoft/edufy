<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AgenTools\Schema\HashProfileVerifier;
use AgenToolsPlatform\Core\Context\ContextAccess;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AiCore\Contracts;
use AiCore\Infrastructure;
use AiCore\Infrastructure\Unavailable\Domain as Disabled;
use AiCore\Tests\Support\AgenToolsContextFixture as Fixture;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once __DIR__.'/../Support/AgenToolsContextFixture.php';

final class AiCorePortBindingsF4Test extends ServiceTestCase
{
    public function test_all_twelve_ports_switch_independently_without_database_access(): void
    {
        $ports = [
            'managed_runtime' => [Contracts\Runtime\ManagedRuntimePort::class,
                Infrastructure\AgenTools\AgenToolsManagedRuntimeAdapter::class, Disabled\UnavailableManagedRuntime::class],
            'text_learning_journey' => [Contracts\Journey\TextLearningJourneyPort::class,
                Infrastructure\Journey\DatabaseTextLearningJourney::class, Disabled\UnavailableTextLearningJourney::class],
            'text_journey_recovery' => [Contracts\Journey\TextJourneyRecoveryPort::class,
                Infrastructure\Journey\DatabaseTextJourneyRecovery::class, Disabled\UnavailableTextJourneyRecovery::class],
            'text_pilot_admission' => [Contracts\Journey\TextPilotAdmissionPort::class,
                Infrastructure\Journey\DatabaseTextPilotAdmission::class, Disabled\UnavailableTextPilotAdmission::class],
            'assistant_transcript_bridge' => [Contracts\ChatTranscript\AssistantTranscriptBridgePort::class,
                Infrastructure\ChatTranscript\MessengerHttpTranscriptBridge::class, Disabled\UnavailableAssistantTranscriptBridge::class],
            'async_source_custody' => [Contracts\ChatTranscript\AsyncSourceCustodyPort::class,
                Infrastructure\ChatTranscript\ContentSourceCustodyClient::class, Disabled\UnavailableAsyncSourceCustody::class],
            'observation_decision_authority' => [Contracts\Observations\ObservationDecisionAuthorityPort::class,
                Infrastructure\Journey\DatabaseTextPilotAdmission::class, Disabled\UnavailableObservationDecisionAuthority::class],
            'observation_source_custody' => [Contracts\Observations\ObservationSourceCustodyPort::class,
                Infrastructure\ChatTranscript\ContentSourceCustodyClient::class, Disabled\UnavailableObservationSourceCustody::class],
            'human_handoff_receiver' => [Contracts\Observations\HumanHandoffReceiverPort::class,
                Infrastructure\ChatTranscript\MessengerHttpTranscriptBridge::class, Disabled\UnavailableHumanHandoffReceiver::class],
            'pedagogical_release_authority' => [Contracts\Profiles\PedagogicalReleaseAuthorityPort::class,
                Infrastructure\Journey\DatabaseTextPilotAdmission::class, Disabled\UnavailablePedagogicalReleaseAuthority::class],
            'pedagogical_evaluation_gate' => [Contracts\Profiles\PedagogicalEvaluationGatePort::class,
                Infrastructure\Journey\DatabaseTextPilotAdmission::class, Disabled\UnavailablePedagogicalEvaluationGate::class],
            'pedagogical_runtime_pin' => [Contracts\Profiles\PedagogicalRuntimePinPort::class,
                Infrastructure\AgenTools\AgenToolsManagedRuntimeAdapter::class, Disabled\UnavailablePedagogicalRuntimePin::class],
        ];
        self::assertSame('none', getenv('EDUFY_TEST_DATABASE'));
        self::assertCount(12, $ports);
        self::assertSame(array_fill_keys(array_keys($ports), false), config('aicore.real_adapters'));
        foreach ([false, true] as $enabled) {
            config(['aicore.real_adapters' => array_fill_keys(array_keys($ports), $enabled)]);
            foreach ($ports as $flag => [$port, $real, $disabled]) {
                self::assertSame($enabled ? $real : $disabled, app($port)::class);
                config(['aicore.real_adapters.'.$flag => ! $enabled]);
                self::assertSame($enabled ? $disabled : $real, app($port)::class);
                config(['aicore.real_adapters.'.$flag => $enabled]);
            }
            self::assertInstanceOf(Infrastructure\Run\UnmeteredPaymentGuard::class, app(Contracts\Run\PaymentGuardPort::class));
        }
        foreach (app('db')->getConnections() as $connection) {
            self::assertNotInstanceOf(PDO::class, $connection->getRawPdo());
            self::assertNotInstanceOf(PDO::class, $connection->getRawReadPdo());
        }
    }

    public function test_missing_school_denies_both_authorities_without_resolving_a_school(): void
    {
        config(['aicore.real_adapters.observation_decision_authority' => true,
            'aicore.real_adapters.pedagogical_release_authority' => true]);
        $observations = app(Contracts\Observations\ObservationDecisionAuthorityPort::class);
        $profiles = app(Contracts\Profiles\PedagogicalReleaseAuthorityPort::class);

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($observations, $profiles): void {
            foreach ([null, ''] as $school) {
                foreach ([
                    $observations->authorizeObservationDecision('teacher', 'student', 'private', $school, 'accept'),
                    $profiles->authorizeProfileAction('teacher', 'release', $school, 'guide', '1'),
                ] as $decision) {
                    self::assertFalse($decision['allowed']);
                    self::assertSame('authority_required', $decision['reason']);
                    self::assertSame(0, $decision['authority_revision']);
                }
            }
        });
    }

    public static function custodyCases(): iterable
    {
        yield 'current content remains available' => ['available'];
        yield 'withdrawn on first read' => ['withdrawn'];
        yield 'withdrawn on live recheck' => ['revoked'];
        yield 'rollback fences the admitted generation' => ['rollback'];
        yield 'deployment disabled' => ['disabled'];
        yield 'actor mismatch propagates' => ['mismatch'];
        yield 'owner failure propagates' => ['outage'];
    }

    #[DataProvider('custodyCases')]
    public function test_custody_without_a_local_withdrawal(string $case): void
    {
        $school = Fixture::SCHOOL;
        $viewer = Fixture::ACTOR;
        $session = 'fixture-session';
        $digest = 'sha-256:'.hash('sha256', 'Evidence');
        config(['aicore.real_adapters.async_source_custody' => true,
            'aicore.real_adapters.observation_source_custody' => true,
            'aicore.real_adapters.text_pilot_admission' => true,
            'aicore.text_sessions' => [$school => [$session => [
                'enabled' => $case !== 'disabled', 'generation' => 1, 'cohort' => 'A', 'environment' => 'test',
                'learner_id' => $viewer, 'consent_ref' => $case === 'mismatch' ? 'other' : null,
                'entry_id' => 'entry', 'class_id' => 'class', 'topic_id' => 'topic', 'section_index' => 1,
                'material_revision' => 3, 'material_digest' => $digest,
            ]]]]);
        app()->instance(ExecutionContext::class, Fixture::context());
        app()->instance(ContextAccess::class, new Fixture);
        app()->instance(CallContext::class, new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'lesson.read']));

        $reader = $this->createMock(Contracts\MaterialPassageReader::class);
        $withdrawn = new Contracts\MaterialPassageRead(Contracts\MaterialPassageStatus::Withdrawn, null);
        if ($case === 'revoked' || $case === 'available') {
            $available = new Contracts\MaterialPassageRead(Contracts\MaterialPassageStatus::Available, [
                'entry_id' => 'entry', 'topic_id' => 'topic', 'version' => 1, 'material_revision' => 3,
                'source_id' => 'source', 'publication_basis_id' => 'basis', 'section_index' => 1,
                'text' => 'Evidence', 'section_hash' => $digest, 'observed_at' => '2026-11-04T15:00:00Z',
                'rights' => ['decision' => 'allowed', 'actor_id' => $viewer, 'school_id' => $school,
                    'class_id' => 'class', 'purpose' => 'lesson.read', 'audience_proof' => 'proof'],
            ]);
            $recheck = $case === 'available' ? $available : $withdrawn;
            $reader->expects(self::exactly(4))->method('read')->willReturn($available, $recheck, $available, $recheck);
        } elseif ($case === 'withdrawn') {
            $reader->expects(self::exactly(2))->method('read')->willReturn($withdrawn);
        } elseif ($case === 'outage') {
            $reader->expects(self::once())->method('read')->willThrowException(new CapabilityUnavailable('read', 'content', 'offline'));
            $this->expectException(CapabilityUnavailable::class);
        } else {
            $reader->expects(self::never())->method('read');
            if ($case === 'mismatch') {
                $this->expectException(DomainException::class);
                $this->expectExceptionMessage('TEXT_ACTOR_MISMATCH');
            }
        }
        app()->bind(Contracts\MaterialPassageReader::class, fn () => $reader);

        $rows = [];
        $this->addReceipt($rows, ['admit', $session, 1], ['learnerId' => $viewer, 'cohortRef' => 'A', 'environment' => 'test']);
        $this->addReceipt($rows, ['lineage', $session, 'payload'], ['sourceRef' => 'entry', 'sourceRevision' => 3, 'purpose' => 'lesson.read']);
        if ($case === 'rollback') {
            $this->addReceipt($rows, ['rollback', 'A'], ['epoch' => 1]);
        }
        $db = DB::getFacadeRoot();
        try {
            // Only replace the journal's storage. Exercise real receipt verification and both port bindings.
            DB::shouldReceive('table->where->where')->andReturnUsing(function (string $column, string $binding) use ($rows) {
                self::assertSame('authorization_binding', $column);
                $query = \Mockery::mock();
                $query->shouldReceive('orderByRaw->first')->andReturn($rows[$binding] ?? null);

                return $query;
            });
            app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $session, $viewer, $case): void {
                $allowed = $case === 'available';
                $fenced = in_array($case, ['rollback', 'disabled'], true);
                $state = app(Contracts\Observations\ObservationSourceCustodyPort::class)->inspectSourceState('material', 'entry', $viewer);
                self::assertSame($allowed ? 'available' : 'material_withdrawn', $state['status']);
                self::assertSame($fenced ? '' : '3', $state['source_content_revision']);
                $decision = app(Contracts\ChatTranscript\AsyncSourceCustodyPort::class)
                    ->verifyDereferenceCustody($school, $session, 'payload', $viewer, 'lesson.read');
                self::assertSame($allowed, $decision->allowed);
                self::assertSame(! $allowed, $decision->closed);
                self::assertSame(! $allowed, $decision->redacted);
                self::assertSame($allowed ? null : 'custody.source_invalidated_or_tombstoned', $decision->reason);
            });
        } finally {
            DB::swap($db);
        }
    }

    private function addReceipt(array &$rows, array $key, array $data): void
    {
        $hashes = app(HashProfileVerifier::class);
        $binding = $hashes->hashV1(Fixture::SCHOOL, 'text.command', $key);
        $receipt = ['binding' => $binding, 'sequence' => 1] + $data;
        $hash = $hashes->hashV1(Fixture::SCHOOL, 'text.receipt', $receipt);

        $sealed = Crypt::encryptString(json_encode($receipt, JSON_THROW_ON_ERROR));
        $rows[$binding] = (object) [
            'response_body' => json_encode(['sequence' => 1, 'sealed' => $sealed], JSON_THROW_ON_ERROR),
            'input_hash' => 'jcs-sha256-v1:'.substr($hash, strlen('sha-256:')),
        ];
    }

    public function test_production_source_never_references_test_witnesses(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));
        $violations = [];
        foreach ($files as $file) {
            if ($file->isFile() && str_contains(file_get_contents($file->getPathname()), 'Synthetic')) {
                $violations[] = $file->getPathname();
            }
        }
        self::assertSame([], $violations);
    }
}
