<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Contracts;
use AiCore\Infrastructure;
use AiCore\Infrastructure\Unavailable\Domain as Disabled;
use Edufy\Testing\ServiceTestCase;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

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
