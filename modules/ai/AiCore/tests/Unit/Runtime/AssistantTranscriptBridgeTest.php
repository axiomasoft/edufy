<?php

declare(strict_types=1);

use AiCore\Infrastructure\Unavailable\Domain\UnavailableAssistantTranscriptBridge;
use AiCore\Tests\Support\SyntheticP08RuntimeWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on the default UnavailableAssistantTranscriptBridge binding', function (): void {
    $stub = new UnavailableAssistantTranscriptBridge;

    foreach ([
        fn () => $stub->acceptIncomingReceipt('s-1', 'ch-1', 'msg-1', 'act-1', 'ast-1', 1, 'idem-1', 'hash-1', 'Hello'),
        fn () => $stub->advanceAndPrepareDelivery('s-1', 'ch-1', 'msg-1', 'act-1', 'idem-1'),
        fn () => $stub->reconcileDeliveryAck('s-1', 'ch-1', 'msg-1', 'idem-1', 'fence-1'),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected CapabilityUnavailable from UnavailableAssistantTranscriptBridge.');
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('ai')
                ->and($e->reason)->toBe('production_inbox_turn_run_wake_protocol_not_configured');
        }
    }
});

it('deduplicates incoming transcript receipts, fences delivery acknowledgements, and suppresses revoked channels', function (): void {
    $witness = new SyntheticP08RuntimeWitnesses;
    $schoolId = '0195f3c0-0000-7000-8000-000000000101';

    $first = $witness->acceptIncomingReceipt($schoolId, 'ch-1', 'msg-1', 'student-1', 'assistant.tutor', 1, 'idem-1', 'hash-1', 'Explain fractions');
    $retry = $witness->acceptIncomingReceipt($schoolId, 'ch-1', 'msg-1', 'student-1', 'assistant.tutor', 1, 'idem-1', 'hash-1', 'Explain fractions');

    expect($first->replayed)->toBeFalse()
        ->and($retry->replayed)->toBeTrue()
        ->and($retry->turnRef)->toBe($first->turnRef)
        ->and($retry->runRef)->toBe($first->runRef);

    $prepared = $witness->advanceAndPrepareDelivery($schoolId, 'ch-1', 'msg-1', 'student-1', 'idem-1');
    expect($prepared->stage)->toBe('ready_for_delivery')
        ->and($prepared->replyText)->toContain('Explain fractions');

    $acked = $witness->reconcileDeliveryAck($schoolId, 'ch-1', 'msg-1', 'idem-1', 'fence:idem-1');
    $reAcked = $witness->reconcileDeliveryAck($schoolId, 'ch-1', 'msg-1', 'idem-1', 'fence:idem-1');
    $conflictAck = $witness->reconcileDeliveryAck($schoolId, 'ch-1', 'msg-1', 'idem-1', 'fence:wrong');

    expect($acked->stage)->toBe('delivered')
        ->and($acked->replayed)->toBeFalse()
        ->and($reAcked->stage)->toBe('delivered')
        ->and($reAcked->replayed)->toBeTrue()
        ->and($conflictAck->stage)->toBe('fenced_conflict');

    // Suppressed channel refuses late delivery.
    $witness->acceptIncomingReceipt($schoolId, 'ch-revoked', 'msg-2', 'student-1', 'assistant.tutor', 2, 'idem-2', 'hash-2', 'Second prompt');
    $witness->suppressChannel($schoolId, 'ch-revoked');
    $suppressed = $witness->advanceAndPrepareDelivery($schoolId, 'ch-revoked', 'msg-2', 'student-1', 'idem-2');
    expect($suppressed->stage)->toBe('suppressed')
        ->and($suppressed->replyText)->toBeNull();
});
