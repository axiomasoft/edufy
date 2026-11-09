<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Infrastructure\Unavailable\Domain\UnavailableAssistantTranscriptBridge;
use Messenger\Tests\Support\SyntheticP08ChatomWitnesses;

it('fails closed on the default UnavailableAssistantTranscriptBridge binding in Messenger', function (): void {
    $stub = new UnavailableAssistantTranscriptBridge;
    $channel = new MessengerChannelRef('ch-1');
    $message = new MessengerMessageRef('msg-1');

    foreach ([
        fn () => $stub->relayIncomingMessage('school-1', $channel, $message, 'u-1', 1, 'Hello'),
        fn () => $stub->deliverAssistantReply('school-1', $channel, $message, 'u-1', 'assistant.tutor', 'Reply', 'fence-1', 1),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected CapabilityUnavailable from Messenger UnavailableAssistantTranscriptBridge.');
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('community')
                ->and($e->reason)->toBe('production_inbox_turn_run_wake_protocol_not_configured');
        }
    }
});

it('deduplicates relayed messages and assistant replies by delivery fence and suppresses stale watermarks', function (): void {
    $witness = new SyntheticP08ChatomWitnesses;
    $channel = new MessengerChannelRef('ch-100');
    $message = new MessengerMessageRef('msg-100');

    $relay1 = $witness->relayIncomingMessage('school-1', $channel, $message, 'student-1', 2, 'Help me');
    $relay2 = $witness->relayIncomingMessage('school-1', $channel, $message, 'student-1', 2, 'Help me');

    expect($relay1->stage)->toBe('relayed_to_ai')
        ->and($relay1->replayed)->toBeFalse()
        ->and($relay2->replayed)->toBeTrue();

    $reply1 = $witness->deliverAssistantReply('school-1', $channel, $message, 'student-1', 'assistant.tutor', 'Step 1 hint', 'fence-100', 2);
    $reply2 = $witness->deliverAssistantReply('school-1', $channel, $message, 'student-1', 'assistant.tutor', 'Step 1 hint', 'fence-100', 2);

    expect($reply1->stage)->toBe('delivered')
        ->and($reply1->replayed)->toBeFalse()
        ->and($reply2->replayed)->toBeTrue()
        ->and($reply2->replyMessageRef)->toBe($reply1->replyMessageRef);

    // Advance channel watermark to 5; late delivery from watermark 3 is suppressed.
    $witness->advanceChannelWatermark('school-1', 'ch-100', 5);
    $staleReply = $witness->deliverAssistantReply('school-1', $channel, $message, 'student-1', 'assistant.tutor', 'Stale reply', 'fence-stale', 3);
    expect($staleReply->stage)->toBe('suppressed_stale_watermark')
        ->and($staleReply->replyMessageRef)->toBeNull();
});
