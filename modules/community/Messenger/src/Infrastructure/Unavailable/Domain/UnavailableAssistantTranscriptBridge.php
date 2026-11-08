<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Contracts\AssistantTranscriptBridgePort;
use Messenger\Contracts\AssistantTranscriptDeliveryReceipt;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;

final class UnavailableAssistantTranscriptBridge implements AssistantTranscriptBridgePort
{
    public function relayIncomingMessage(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $senderId,
        int $sourceWatermark,
        string $body,
    ): AssistantTranscriptDeliveryReceipt {
        throw new CapabilityUnavailable('community.chatom.transcript_bridge', 'community', 'production_inbox_turn_run_wake_protocol_not_configured');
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
        throw new CapabilityUnavailable('community.chatom.transcript_bridge', 'community', 'production_inbox_turn_run_wake_protocol_not_configured');
    }
}
