<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\ChatTranscript\AssistantTranscriptBridgePort;
use AiCore\Contracts\ChatTranscript\TranscriptBridgeReceipt;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableAssistantTranscriptBridge implements AssistantTranscriptBridgePort
{
    public function acceptIncomingReceipt(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $actorId,
        string $assistantRef,
        int $sourceWatermark,
        string $idempotencyKey,
        string $requestHash,
        string $promptText,
    ): TranscriptBridgeReceipt {
        throw new CapabilityUnavailable('ai.chat_transcript.bridge', 'ai', 'production_inbox_turn_run_wake_protocol_not_configured');
    }

    public function advanceAndPrepareDelivery(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $actorId,
        string $idempotencyKey,
    ): TranscriptBridgeReceipt {
        throw new CapabilityUnavailable('ai.chat_transcript.bridge', 'ai', 'production_inbox_turn_run_wake_protocol_not_configured');
    }

    public function reconcileDeliveryAck(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $idempotencyKey,
        string $deliveryFence,
    ): TranscriptBridgeReceipt {
        throw new CapabilityUnavailable('ai.chat_transcript.bridge', 'ai', 'production_inbox_turn_run_wake_protocol_not_configured');
    }
}
