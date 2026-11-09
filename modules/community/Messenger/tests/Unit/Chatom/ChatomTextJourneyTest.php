<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\ChatTranscript\QualifyChatomDriver;
use Messenger\Infrastructure\Unavailable\Domain\UnavailableChatomDriverQualification;
use Messenger\Tests\Support\SyntheticP08ChatomWitnesses;

it('fails closed on the default UnavailableChatomDriverQualification binding', function (): void {
    $stub = new UnavailableChatomDriverQualification;

    foreach ([
        fn () => $stub->verifyKnowledgeCitationPin('school:1', 'ch-1', 'u-1', 'src-1', 1),
        fn () => $stub->verifyOptimisticRetryEnvelope('school:1', 'ch-1', 'client-1', ['body' => 'hi']),
        fn () => $stub->verifyHydrationTokenFence('ch-1', 2, 1, 'reconnect'),
        fn () => $stub->verifyPushPrivacyGate('ch-1', 'msg-1', 'u-2', 'published', 'offline'),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected CapabilityUnavailable from UnavailableChatomDriverQualification.');
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('community')
                ->and($e->reason)->toBe('compatible_chatom_capability_not_configured');
        }
    }
});

it('qualifies optimistic retry idempotency, pinned knowledge citations, and hydration token fencing on the Chatom 0.2.0 witness', function (): void {
    $witness = new SyntheticP08ChatomWitnesses;
    $qualifier = new QualifyChatomDriver($witness);

    $witness->registerKnowledgeSource('school:s1', 'knowkit:doc:10', 4, ['student-1', 'teacher-1'], false);

    // Citation pin requires positive revision and authorized viewer.
    expect($qualifier->checkCitationPin('school:s1', 'ch-1', 'student-1', 'knowkit:doc:10', null)->allowed)->toBeFalse()
        ->and($qualifier->checkCitationPin('school:s1', 'ch-1', 'outsider-9', 'knowkit:doc:10', 4)->allowed)->toBeFalse()
        ->and($qualifier->checkCitationPin('school:s1', 'ch-1', 'student-1', 'knowkit:doc:10', 4)->allowed)->toBeTrue();

    // Optimistic retry deduplicates identical payload and rejects conflicting payload on same client_key.
    $first = $qualifier->checkOptimisticRetry('school:s1', 'ch-1', 'ck-01', ['body' => 'hello', 'attachments' => []]);
    $retry = $qualifier->checkOptimisticRetry('school:s1', 'ch-1', 'ck-01', ['body' => 'hello', 'attachments' => []]);
    $conflict = $qualifier->checkOptimisticRetry('school:s1', 'ch-1', 'ck-01', ['body' => 'tampered', 'attachments' => []]);

    expect($first->allowed)->toBeTrue()
        ->and($first->metadata['replayed'])->toBeFalse()
        ->and($retry->allowed)->toBeTrue()
        ->and($retry->metadata['replayed'])->toBeTrue()
        ->and($conflict->allowed)->toBeFalse()
        ->and($conflict->reason)->toBe('chatom.client_key_payload_conflict');

    // Hydration token fence rejects stale completing token after channel switch/reconnect.
    $staleHydration = $qualifier->checkHydrationFence('ch-1', activeToken: 5, completingToken: 4, lifecycleEvent: 'channel_switch');
    $currentHydration = $qualifier->checkHydrationFence('ch-1', activeToken: 5, completingToken: 5, lifecycleEvent: 'reconnect');

    expect($staleHydration->allowed)->toBeFalse()
        ->and($staleHydration->reason)->toBe('chatom.stale_hydration_token_fenced')
        ->and($currentHydration->allowed)->toBeTrue();
});
