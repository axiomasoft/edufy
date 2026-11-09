<?php

declare(strict_types=1);

namespace Messenger\Tests\Support;

use Messenger\Contracts\AssistantTranscriptBridgePort;
use Messenger\Contracts\AssistantTranscriptDeliveryReceipt;
use Messenger\Contracts\ChatomDriverQualificationPort;
use Messenger\Contracts\ChatomQualificationDecision;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;

/**
 * SYNTHETIC test witness for P08 (I27, I28, I31): Chatom 0.2.0 qualification
 * and Messenger-side durable assistant transcript delivery bridge.
 */
final class SyntheticP08ChatomWitnesses implements AssistantTranscriptBridgePort, ChatomDriverQualificationPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_CHATOM_AGENTOOLS_P08_WITNESS';

    /** @var array<string, array{current_revision: int, viewers: list<string>, withdrawn: bool}> */
    private array $knowledgeSources = [];

    /** @var array<string, string> */
    private array $clientRetryHashes = [];

    /** @var array<string, AssistantTranscriptDeliveryReceipt> */
    private array $relayedReceipts = [];

    /** @var array<string, AssistantTranscriptDeliveryReceipt> */
    private array $deliveredReplies = [];

    /** @var array<string, int> */
    private array $channelWatermarks = [];

    private bool $persistReplyViaMessengerPort = false;

    public function enableMessengerPortPersistence(bool $enabled = true): void
    {
        $this->persistReplyViaMessengerPort = $enabled;
    }

    /**
     * @param  list<string>  $allowedViewers
     */
    public function registerKnowledgeSource(
        string $space,
        string $sourceKey,
        int $currentRevision,
        array $allowedViewers,
        bool $withdrawn = false,
    ): void {
        $this->knowledgeSources[$space.':'.$sourceKey] = [
            'current_revision' => $currentRevision,
            'viewers' => $allowedViewers,
            'withdrawn' => $withdrawn,
        ];
    }

    public function advanceChannelWatermark(string $schoolId, string $channelRef, int $watermark): void
    {
        $this->channelWatermarks[$schoolId.':'.$channelRef] = $watermark;
    }

    public function verifyKnowledgeCitationPin(
        string $space,
        string $channelRef,
        string $viewerId,
        string $sourceKey,
        ?int $pinnedRevision,
    ): ChatomQualificationDecision {
        if ($pinnedRevision === null) {
            return new ChatomQualificationDecision(
                allowed: false,
                check: 'citation_pin',
                reason: 'chatom.citation_requires_pinned_revision',
                revision: null,
                redacted: true,
                metadata: ['witness' => self::WITNESS_KIND, 'channel_ref' => $channelRef],
            );
        }

        $source = $this->knowledgeSources[$space.':'.$sourceKey] ?? null;
        if ($source === null || $source['withdrawn'] || ! in_array($viewerId, $source['viewers'], true) || $pinnedRevision > $source['current_revision']) {
            return new ChatomQualificationDecision(
                allowed: false,
                check: 'citation_pin',
                reason: 'chatom.citation_unauthorized_or_withdrawn',
                revision: $pinnedRevision,
                redacted: true,
                metadata: ['witness' => self::WITNESS_KIND, 'channel_ref' => $channelRef],
            );
        }

        return new ChatomQualificationDecision(
            allowed: true,
            check: 'citation_pin',
            reason: 'chatom.citation_pin_verified',
            revision: $pinnedRevision,
            redacted: false,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'space' => $space,
                'source_key' => $sourceKey,
            ],
        );
    }

    public function verifyOptimisticRetryEnvelope(
        string $space,
        string $channelRef,
        string $clientKey,
        array $payload,
    ): ChatomQualificationDecision {
        ksort($payload);
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $key = $space.':'.$channelRef.':'.$clientKey;

        if (! isset($this->clientRetryHashes[$key])) {
            $this->clientRetryHashes[$key] = $hash;

            return new ChatomQualificationDecision(
                allowed: true,
                check: 'optimistic_retry',
                reason: 'chatom.accepted_first_send',
                metadata: ['witness' => self::WITNESS_KIND, 'replayed' => false],
            );
        }

        if ($this->clientRetryHashes[$key] === $hash) {
            return new ChatomQualificationDecision(
                allowed: true,
                check: 'optimistic_retry',
                reason: 'chatom.idempotent_retry_reused',
                metadata: ['witness' => self::WITNESS_KIND, 'replayed' => true],
            );
        }

        return new ChatomQualificationDecision(
            allowed: false,
            check: 'optimistic_retry',
            reason: 'chatom.client_key_payload_conflict',
            metadata: ['witness' => self::WITNESS_KIND, 'replayed' => false],
        );
    }

    public function verifyHydrationTokenFence(
        string $channelRef,
        int $activeToken,
        int $completingToken,
        string $lifecycleEvent,
    ): ChatomQualificationDecision {
        if ($completingToken < $activeToken) {
            return new ChatomQualificationDecision(
                allowed: false,
                check: 'hydration_fence',
                reason: 'chatom.stale_hydration_token_fenced',
                revision: $completingToken,
                metadata: [
                    'witness' => self::WITNESS_KIND,
                    'channel_ref' => $channelRef,
                    'active_token' => $activeToken,
                    'lifecycle_event' => $lifecycleEvent,
                ],
            );
        }

        return new ChatomQualificationDecision(
            allowed: true,
            check: 'hydration_fence',
            reason: 'chatom.hydration_token_current',
            revision: $completingToken,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'channel_ref' => $channelRef,
                'active_token' => $activeToken,
                'lifecycle_event' => $lifecycleEvent,
            ],
        );
    }

    public function verifyPushPrivacyGate(
        string $channelRef,
        string $messageRef,
        string $recipientId,
        string $messageStatus,
        string $presenceState,
    ): ChatomQualificationDecision {
        if ($messageStatus !== 'published') {
            return new ChatomQualificationDecision(
                allowed: false,
                check: 'push_privacy',
                reason: 'chatom.non_published_message_push_suppressed',
                redacted: true,
                metadata: [
                    'witness' => self::WITNESS_KIND,
                    'push_dispatched' => false,
                    'body_leaked' => false,
                    'recipient_id' => $recipientId,
                ],
            );
        }

        if ($presenceState === 'active_foreground') {
            return new ChatomQualificationDecision(
                allowed: false,
                check: 'push_privacy',
                reason: 'chatom.active_foreground_push_suppressed',
                redacted: true,
                metadata: [
                    'witness' => self::WITNESS_KIND,
                    'push_dispatched' => false,
                    'body_leaked' => false,
                    'recipient_id' => $recipientId,
                ],
            );
        }

        return new ChatomQualificationDecision(
            allowed: true,
            check: 'push_privacy',
            reason: 'chatom.redacted_wake_push_permitted',
            redacted: true,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'push_dispatched' => true,
                'body_leaked' => false,
                'recipient_id' => $recipientId,
            ],
        );
    }

    public function relayIncomingMessage(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $senderId,
        int $sourceWatermark,
        string $body,
    ): AssistantTranscriptDeliveryReceipt {
        $key = $schoolId.':'.$channel->ref.':'.$message->ref;
        $this->channelWatermarks[$schoolId.':'.$channel->ref] = max(
            $sourceWatermark,
            $this->channelWatermarks[$schoolId.':'.$channel->ref] ?? 0,
        );

        if (isset($this->relayedReceipts[$key])) {
            $existing = $this->relayedReceipts[$key];

            return new AssistantTranscriptDeliveryReceipt(
                schoolId: $existing->schoolId,
                channelRef: $existing->channelRef,
                sourceMessageRef: $existing->sourceMessageRef,
                replyMessageRef: $existing->replyMessageRef,
                assistantRef: $existing->assistantRef,
                sessionRef: $existing->sessionRef,
                stage: $existing->stage,
                replayed: true,
                deliveryFence: $existing->deliveryFence,
                reason: $existing->reason,
                metadata: $existing->metadata,
            );
        }

        $receipt = new AssistantTranscriptDeliveryReceipt(
            schoolId: $schoolId,
            channelRef: $channel->ref,
            sourceMessageRef: $message->ref,
            replyMessageRef: null,
            assistantRef: 'assistant.tutor',
            sessionRef: 'sess:'.substr(hash('sha256', $schoolId.':'.$channel->ref), 0, 12),
            stage: 'relayed_to_ai',
            replayed: false,
            deliveryFence: 'relay:'.$message->ref.':'.$sourceWatermark,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'watermark' => $sourceWatermark,
            ],
        );
        $this->relayedReceipts[$key] = $receipt;

        return $receipt;
    }

    public function deliverAssistantReply(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $sourceMessage,
        string $actorId,
        string $assistantRef,
        string $replyBody,
        string $deliveryFence,
        int $expectedWatermark,
    ): AssistantTranscriptDeliveryReceipt {
        $fenceKey = $schoolId.':'.$channel->ref.':'.$deliveryFence;
        if (isset($this->deliveredReplies[$fenceKey])) {
            $existing = $this->deliveredReplies[$fenceKey];

            return new AssistantTranscriptDeliveryReceipt(
                schoolId: $existing->schoolId,
                channelRef: $existing->channelRef,
                sourceMessageRef: $existing->sourceMessageRef,
                replyMessageRef: $existing->replyMessageRef,
                assistantRef: $existing->assistantRef,
                sessionRef: $existing->sessionRef,
                stage: $existing->stage,
                replayed: true,
                deliveryFence: $existing->deliveryFence,
                reason: $existing->reason,
                metadata: $existing->metadata,
            );
        }

        $currentWatermark = $this->channelWatermarks[$schoolId.':'.$channel->ref] ?? $expectedWatermark;
        if ($expectedWatermark < $currentWatermark) {
            return new AssistantTranscriptDeliveryReceipt(
                schoolId: $schoolId,
                channelRef: $channel->ref,
                sourceMessageRef: $sourceMessage->ref,
                replyMessageRef: null,
                assistantRef: $assistantRef,
                sessionRef: 'sess:'.substr(hash('sha256', $schoolId.':'.$channel->ref), 0, 12),
                stage: 'suppressed_stale_watermark',
                replayed: false,
                deliveryFence: $deliveryFence,
                reason: 'messenger.stale_watermark_fenced',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $replyRef = 'msg-reply-'.substr(hash('sha256', $fenceKey), 0, 12);
        if ($this->persistReplyViaMessengerPort && app()->bound(MessengerPort::class)) {
            $sent = app(MessengerPort::class)->send(
                channelRef: $channel,
                senderId: $actorId,
                body: $replyBody,
            );
            $replyRef = $sent->ref;
        }

        $receipt = new AssistantTranscriptDeliveryReceipt(
            schoolId: $schoolId,
            channelRef: $channel->ref,
            sourceMessageRef: $sourceMessage->ref,
            replyMessageRef: $replyRef,
            assistantRef: $assistantRef,
            sessionRef: 'sess:'.substr(hash('sha256', $schoolId.':'.$channel->ref), 0, 12),
            stage: 'delivered',
            replayed: false,
            deliveryFence: $deliveryFence,
            metadata: ['witness' => self::WITNESS_KIND],
        );
        $this->deliveredReplies[$fenceKey] = $receipt;

        return $receipt;
    }
}
