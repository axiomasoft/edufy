<?php

declare(strict_types=1);

namespace Messenger\Application\ChatTranscript;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\AssistantTranscriptBridgePort;
use Messenger\Contracts\AssistantTranscriptDeliveryReceipt;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Chatom\HeldMessageIdentity;

/**
 * Coordinates the Messenger-owned side of the single durable transcript bridge:
 * verifies private channel binding, prescreens assistant replies outside SQL, and delegates to the bridge port.
 */
final readonly class DeliverAssistantTranscriptReply
{
    public function __construct(
        private AssistantTranscriptBridgePort $bridge,
        private TenantContext $tenant,
        private PrescreenGate $prescreen,
    ) {}

    public function relayIncoming(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $senderId,
        int $sourceWatermark,
        string $body,
    ): AssistantTranscriptDeliveryReceipt {
        if (! $this->outsideLocalTransaction()) {
            throw new LogicException('MESSENGER_BRIDGE_RELAY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        $this->assertBoundChannel($schoolId, $channel, $senderId);

        return $this->bridge->relayIncomingMessage(
            schoolId: $schoolId,
            channel: $channel,
            message: $message,
            senderId: $senderId,
            sourceWatermark: $sourceWatermark,
            body: $body,
        );
    }

    public function deliverReply(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $sourceMessage,
        string $actorId,
        string $assistantRef,
        string $replyBody,
        string $deliveryFence,
        int $expectedWatermark,
    ): AssistantTranscriptDeliveryReceipt {
        if (! $this->outsideLocalTransaction()) {
            throw new LogicException('MESSENGER_BRIDGE_DELIVERY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        $binding = $this->assertBoundChannel($schoolId, $channel, $actorId);
        if (($binding['assistant_ref'] ?? null) !== $assistantRef) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_ASSISTANT_MISMATCH');
        }

        $decision = $this->prescreen->screen([
            'subject_type' => 'message',
            'request_id' => HeldMessageIdentity::request($schoolId, $channel->ref, $assistantRef, $deliveryFence, $replyBody),
            'school_id' => $schoolId,
            'body' => $replyBody,
            'surface' => 'school_messenger',
            'minor_surface' => true,
        ]);

        if (($decision['state'] ?? null) !== 'published' || ($decision['published_body'] ?? $replyBody) !== $replyBody) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_REPLY_PRESCREEN_REJECTED');
        }

        return $this->bridge->deliverAssistantReply(
            schoolId: $schoolId,
            channel: $channel,
            sourceMessage: $sourceMessage,
            actorId: $actorId,
            assistantRef: $assistantRef,
            replyBody: $replyBody,
            deliveryFence: $deliveryFence,
            expectedWatermark: $expectedWatermark,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function assertBoundChannel(string $schoolId, MessengerChannelRef $channel, string $subjectId): array
    {
        $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->first();
        if (! $meta instanceof ChannelMeta || $meta->school_id !== $schoolId || ! is_array($meta->agentools_binding)) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_BINDING_REQUIRED');
        }
        $binding = $meta->agentools_binding;
        if (($binding['tenant'] ?? null) !== 'school:'.$schoolId
            || ($binding['channel_ref'] ?? null) !== $channel->ref
            || ($binding['subject_ref'] ?? null) !== $subjectId
            || ! is_string($binding['assistant_ref'] ?? null)) {
            throw new AuthorizationException('MESSENGER_TRANSCRIPT_BINDING_MISMATCH');
        }

        return $binding;
    }

    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }
}
