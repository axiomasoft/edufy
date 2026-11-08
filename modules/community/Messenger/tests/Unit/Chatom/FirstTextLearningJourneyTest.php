<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Infrastructure\Unavailable\Domain\UnavailableTextJourneyTranscript;
use Messenger\Tests\Support\SyntheticP09MessengerJourneyWitnesses;

it('fails closed when admitted text journey deployment is not configured and records turns via synthetic witness', function (): void {
    $unavailable = new UnavailableTextJourneyTranscript;
    $channel = new MessengerChannelRef('chan-p09-1');
    $msg = new MessengerMessageRef('msg-p09-1');

    expect(fn () => $unavailable->appendStudentTurnMessage(
        schoolId: 'school-1',
        channel: $channel,
        message: $msg,
        learnerId: 'student-1',
        sessionId: 'sess-1',
        turnSequence: 1,
        body: 'Привет, помоги с задачей!',
        operationId: 'op-1',
    ))->toThrow(CapabilityUnavailable::class, 'admitted_text_journey_deployment_not_configured');

    $witness = new SyntheticP09MessengerJourneyWitnesses;
    $studentReceipt = $witness->appendStudentTurnMessage(
        schoolId: 'school-1',
        channel: $channel,
        message: $msg,
        learnerId: 'student-1',
        sessionId: 'sess-1',
        turnSequence: 1,
        body: 'Привет, помоги с задачей!',
        operationId: 'op-1',
    );
    $replyReceipt = $witness->appendAssistantTurnReply(
        schoolId: 'school-1',
        channel: $channel,
        sourceMessage: $msg,
        learnerId: 'student-1',
        assistantRef: 'assistant.tutor',
        sessionId: 'sess-1',
        turnSequence: 1,
        replyBody: 'Давай разберём условие по шагам.',
        deliveryFence: 'fence-1',
    );

    expect($studentReceipt->status)->toBe('recorded')
        ->and($replyReceipt->status)->toBe('delivered')
        ->and($witness->readTurnHistory('school-1', $channel, 'student-1', 'sess-1')['turns'])->toHaveCount(2);
});
