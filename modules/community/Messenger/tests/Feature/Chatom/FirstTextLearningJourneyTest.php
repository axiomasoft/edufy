<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Messenger\Application\ChatTranscript\CoordinateTextJourneyTranscript;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;
use Messenger\Contracts\TextJourneyTranscriptPort;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Tests\Support\SyntheticP09MessengerJourneyWitnesses;

require_once dirname(__DIR__).'/support.php';

it('coordinates student turn intake, prescreened assistant reply, and turn history on guarded PG16', function (): void {
    messengerSeedPolicies();
    $witness = new SyntheticP09MessengerJourneyWitnesses;
    $witness->enableMessengerPortPersistence(true);
    app()->instance(TextJourneyTranscriptPort::class, $witness);

    app()->instance(PrescreenGate::class, new class implements PrescreenGate
    {
        public function screen(array $request): array
        {
            if (str_contains((string) ($request['body'] ?? ''), 'BLOCKED_CONTENT')) {
                return ['state' => 'rejected', 'reasons' => ['unsafe_reply']];
            }

            return [
                'state' => 'published',
                'published_body' => (string) ($request['body'] ?? ''),
            ];
        }

        public function resolveHeld(array $resolution): array
        {
            return ['state' => 'published'];
        }
    });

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
        $meta = ChannelMeta::factory()->create([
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

        $service = app(CoordinateTextJourneyTranscript::class);
        $studentMsg = $driver->send($channelRef, $studentId, 'Объясни второй закон Ньютона.');

        $turn1 = $service->recordStudentTurn(
            schoolId: $schoolId,
            channel: $channelRef,
            message: $studentMsg,
            learnerId: $studentId,
            sessionId: $sessionId,
            turnSequence: 1,
            body: 'Объясни второй закон Ньютона.',
            operationId: 'op-msg-turn-1',
        );

        expect($turn1->status)->toBe('recorded')
            ->and($turn1->watermark)->toBe(1);

        expect(fn () => $service->recordAssistantReply(
            schoolId: $schoolId,
            channel: $channelRef,
            sourceMessage: $studentMsg,
            learnerId: $studentId,
            assistantRef: 'assistant.tutor',
            sessionId: $sessionId,
            turnSequence: 1,
            replyBody: 'BLOCKED_CONTENT unsafe',
            deliveryFence: 'fence-blocked',
        ))->toThrow(AuthorizationException::class, 'MESSENGER_TEXT_JOURNEY_PRESCREEN_REJECTED');

        $reply1 = $service->recordAssistantReply(
            schoolId: $schoolId,
            channel: $channelRef,
            sourceMessage: $studentMsg,
            learnerId: $studentId,
            assistantRef: 'assistant.tutor',
            sessionId: $sessionId,
            turnSequence: 1,
            replyBody: 'Ускорение тела прямо пропорционально равнодействующей силе: F = m * a.',
            deliveryFence: 'fence-newton-2',
        );

        expect($reply1->status)->toBe('delivered')
            ->and($reply1->watermark)->toBe(2);

        $history = $service->readHistory($schoolId, $channelRef, $studentId, $sessionId);
        expect($history['turns'])->toHaveCount(2)
            ->and($driver->history($channelRef)->messages)->toHaveCount(2);
    });
});
