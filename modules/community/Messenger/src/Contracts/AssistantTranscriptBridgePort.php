<?php

declare(strict_types=1);

namespace Messenger\Contracts;

interface AssistantTranscriptBridgePort
{
    public function relayIncomingMessage(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $senderId,
        int $sourceWatermark,
        string $body,
    ): AssistantTranscriptDeliveryReceipt;

    public function deliverAssistantReply(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $sourceMessage,
        string $actorId,
        string $assistantRef,
        string $replyBody,
        string $deliveryFence,
        int $expectedWatermark,
    ): AssistantTranscriptDeliveryReceipt;
}
