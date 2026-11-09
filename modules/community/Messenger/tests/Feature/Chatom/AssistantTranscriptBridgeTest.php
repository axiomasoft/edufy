<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Messenger\Application\ChatTranscript\DeliverAssistantTranscriptReply;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\AssistantTranscriptBridgePort;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Tests\Support\SyntheticP08ChatomWitnesses;

require_once dirname(__DIR__).'/support.php';

it('verifies private channel agentools_binding, prescreens assistant replies outside SQL, and deduplicates transcript delivery', function (): void {
    messengerSeedPolicies();
    $witness = new SyntheticP08ChatomWitnesses;
    $witness->enableMessengerPortPersistence(true);
    app()->instance(AssistantTranscriptBridgePort::class, $witness);

    app()->instance(PrescreenGate::class, new class implements PrescreenGate
    {
        public function screen(array $request): array
        {
            if (str_contains((string) ($request['body'] ?? ''), 'UNSAFE_REPLY')) {
                return ['state' => 'rejected', 'reasons' => ['unsafe_assistant_output']];
            }

            return [
                'state' => 'published',
                'published_body' => is_string($request['body'] ?? null) ? $request['body'] : '',
            ];
        }

        public function resolveHeld(array $resolution): array
        {
            return ['state' => 'published'];
        }
    });

    $schoolId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $driver = app(MessengerPort::class);

    $channelRef = messengerRunForSchool($schoolId, fn () => $driver->createChannel(
        kind: ChannelKind::Group,
        schoolId: $schoolId,
        memberUserIds: [$studentId],
    ));

    messengerRunForSchool($schoolId, function () use ($schoolId, $studentId, $channelRef, $driver): void {
        $meta = ChannelMeta::factory()->create([
            'chatom_channel_ref' => $channelRef->ref,
            'kind' => ChannelKind::Group,
            'school_id' => $schoolId,
            'provisioned_by' => $studentId,
            'agentools_binding' => null,
        ]);

        $service = app(DeliverAssistantTranscriptReply::class);
        $sourceMsg = $driver->send($channelRef, $studentId, 'Can you explain Newton laws?');

        // Without agentools_binding on ChannelMeta, relay/delivery fails closed.
        expect(fn () => $service->relayIncoming(
            schoolId: $schoolId,
            channel: $channelRef,
            message: $sourceMsg,
            senderId: $studentId,
            sourceWatermark: 1,
            body: 'Can you explain Newton laws?',
        ))->toThrow(AuthorizationException::class, 'MESSENGER_TRANSCRIPT_BINDING_REQUIRED');

        // Bind private transcript metadata on ChannelMeta.
        $meta->forceFill([
            'agentools_binding' => [
                'tenant' => 'school:'.$schoolId,
                'channel_ref' => $channelRef->ref,
                'subject_ref' => $studentId,
                'assistant_ref' => 'assistant.tutor',
                'session_ref' => 'sess-newton-1',
            ],
        ])->save();

        $relayed = $service->relayIncoming(
            schoolId: $schoolId,
            channel: $channelRef,
            message: $sourceMsg,
            senderId: $studentId,
            sourceWatermark: 1,
            body: 'Can you explain Newton laws?',
        );
        expect($relayed->stage)->toBe('relayed_to_ai')
            ->and($relayed->replayed)->toBeFalse();

        // Prescreen rejection blocks assistant reply before delivery.
        expect(fn () => $service->deliverReply(
            schoolId: $schoolId,
            channel: $channelRef,
            sourceMessage: $sourceMsg,
            actorId: $studentId,
            assistantRef: 'assistant.tutor',
            replyBody: 'UNSAFE_REPLY content',
            deliveryFence: 'fence-unsafe',
            expectedWatermark: 1,
        ))->toThrow(AuthorizationException::class, 'MESSENGER_TRANSCRIPT_REPLY_PRESCREEN_REJECTED');

        // Valid assistant reply is prescreened, persisted once, and replayed idempotently on retry.
        $delivered1 = $service->deliverReply(
            schoolId: $schoolId,
            channel: $channelRef,
            sourceMessage: $sourceMsg,
            actorId: $studentId,
            assistantRef: 'assistant.tutor',
            replyBody: 'First law is inertia.',
            deliveryFence: 'fence-newton-1',
            expectedWatermark: 1,
        );
        $delivered2 = $service->deliverReply(
            schoolId: $schoolId,
            channel: $channelRef,
            sourceMessage: $sourceMsg,
            actorId: $studentId,
            assistantRef: 'assistant.tutor',
            replyBody: 'First law is inertia.',
            deliveryFence: 'fence-newton-1',
            expectedWatermark: 1,
        );

        expect($delivered1->stage)->toBe('delivered')
            ->and($delivered1->replayed)->toBeFalse()
            ->and($delivered2->replayed)->toBeTrue()
            ->and($delivered2->replyMessageRef)->toBe($delivered1->replyMessageRef)
            ->and($driver->history($channelRef)->messages)->toHaveCount(2);
    });
});
