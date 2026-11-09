<?php

declare(strict_types=1);

namespace AiCore\Contracts\ChatTranscript;

interface AssistantTranscriptBridgePort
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
    ): TranscriptBridgeReceipt;

    public function advanceAndPrepareDelivery(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $actorId,
        string $idempotencyKey,
    ): TranscriptBridgeReceipt;

    public function reconcileDeliveryAck(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $idempotencyKey,
        string $deliveryFence,
    ): TranscriptBridgeReceipt;
}
