<?php

declare(strict_types=1);

use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Tests\Support\SyntheticP09MessengerJourneyWitnesses;

it('deduplicates retried student turn messages and assistant delivery fences after restart', function (): void {
    $witness = new SyntheticP09MessengerJourneyWitnesses;
    $channel = new MessengerChannelRef('chan-rec-1');
    $msg = new MessengerMessageRef('msg-rec-1');

    $first = $witness->appendStudentTurnMessage('school-1', $channel, $msg, 'student-1', 'sess-1', 1, 'Вопрос 1', 'op-rec-1');
    $retry = $witness->appendStudentTurnMessage('school-1', $channel, $msg, 'student-1', 'sess-1', 1, 'Вопрос 1', 'op-rec-1');

    $reply1 = $witness->appendAssistantTurnReply('school-1', $channel, $msg, 'student-1', 'assistant.tutor', 'sess-1', 1, 'Ответ 1', 'fence-rec-1');
    $reply2 = $witness->appendAssistantTurnReply('school-1', $channel, $msg, 'student-1', 'assistant.tutor', 'sess-1', 1, 'Ответ 1', 'fence-rec-1');

    expect($first->replayed)->toBeFalse()
        ->and($retry->replayed)->toBeTrue()
        ->and($retry->status)->toBe('deduplicated')
        ->and($reply1->replayed)->toBeFalse()
        ->and($reply2->replayed)->toBeTrue()
        ->and($reply2->messageRef)->toBe($reply1->messageRef)
        ->and($witness->readTurnHistory('school-1', $channel, 'student-1', 'sess-1')['turns'])->toHaveCount(2);
});
