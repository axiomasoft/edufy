<?php

declare(strict_types=1);

namespace Messenger\Contracts;

interface ChatomDriverQualificationPort
{
    public function verifyKnowledgeCitationPin(
        string $space,
        string $channelRef,
        string $viewerId,
        string $sourceKey,
        ?int $pinnedRevision,
    ): ChatomQualificationDecision;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyOptimisticRetryEnvelope(
        string $space,
        string $channelRef,
        string $clientKey,
        array $payload,
    ): ChatomQualificationDecision;

    public function verifyHydrationTokenFence(
        string $channelRef,
        int $activeToken,
        int $completingToken,
        string $lifecycleEvent,
    ): ChatomQualificationDecision;

    public function verifyPushPrivacyGate(
        string $channelRef,
        string $messageRef,
        string $recipientId,
        string $messageStatus,
        string $presenceState,
    ): ChatomQualificationDecision;
}
