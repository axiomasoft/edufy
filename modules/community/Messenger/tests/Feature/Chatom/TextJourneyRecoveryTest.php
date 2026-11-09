<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Application\ChatTranscript\CoordinateTextJourneyTranscript;
use Messenger\Application\ChatTranscript\QualifyTextJourneySafety;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;
use Messenger\Contracts\TextJourneySafetyMatrixPort;
use Messenger\Contracts\TextJourneyTranscriptPort;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Tests\Support\SyntheticP09MessengerJourneyWitnesses;

require_once dirname(__DIR__).'/support.php';

it('recovers transcript delivery after restart without duplicate messages and refuses inside-transaction calls on guarded PG16', function (): void {
    messengerSeedPolicies();
    $witness = new SyntheticP09MessengerJourneyWitnesses;
    app()->instance(TextJourneyTranscriptPort::class, $witness);
    app()->instance(TextJourneySafetyMatrixPort::class, $witness);

    $schoolId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $sessionId = (string) Str::uuid7();
    $driver = app(MessengerPort::class);

    $channelRef = messengerRunForSchool($schoolId, fn () => $driver->createChannel(
        kind: ChannelKind::Group,
        schoolId: $schoolId,
        memberUserIds: [$studentId],
    ));

    messengerRunForSchool($schoolId, function () use ($schoolId, $studentId, $sessionId, $channelRef, $driver): void {
        ChannelMeta::factory()->create([
            'chatom_channel_ref' => $channelRef->ref,
            'kind' => ChannelKind::Group,
            'school_id' => $schoolId,
            'provisioned_by' => $studentId,
            'agentools_binding' => [
                'tenant' => 'school:'.$schoolId,
                'channel_ref' => $channelRef->ref,
                'subject_ref' => $studentId,
                'assistant_ref' => 'assistant.tutor',
                'session_ref' => $sessionId,
            ],
        ]);

        $msg = $driver->send($channelRef, $studentId, 'Повтор после рестарта воркера');
        $transcript = app(CoordinateTextJourneyTranscript::class);
        $safety = app(QualifyTextJourneySafety::class);

        DB::transaction(function () use ($transcript, $schoolId, $channelRef, $msg, $studentId, $sessionId): void {
            expect(fn () => $transcript->recordStudentTurn(
                schoolId: $schoolId,
                channel: $channelRef,
                message: $msg,
                learnerId: $studentId,
                sessionId: $sessionId,
                turnSequence: 1,
                body: 'Повтор после рестарта воркера',
                operationId: 'op-tx-1',
            ))->toThrow(LogicException::class, 'MESSENGER_TEXT_JOURNEY_REQUIRES_NO_TRANSACTION');
        });

        $first = $transcript->recordStudentTurn($schoolId, $channelRef, $msg, $studentId, $sessionId, 1, 'Повтор после рестарта воркера', 'op-restart-1');
        $second = $transcript->recordStudentTurn($schoolId, $channelRef, $msg, $studentId, $sessionId, 1, 'Повтор после рестарта воркера', 'op-restart-1');
        $reconciled = $safety->evaluate($schoolId, $channelRef, $msg, $studentId, 'restart_reconcile');

        expect($first->replayed)->toBeFalse()
            ->and($second->replayed)->toBeTrue()
            ->and($reconciled->verdict)->toBe('reconciled_after_restart');
    });
});
