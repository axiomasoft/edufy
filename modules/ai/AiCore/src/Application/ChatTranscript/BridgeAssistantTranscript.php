<?php

declare(strict_types=1);

namespace AiCore\Application\ChatTranscript;

use AiCore\Contracts\ChatTranscript\AssistantTranscriptBridgePort;
use AiCore\Contracts\ChatTranscript\TranscriptBridgeReceipt;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

/**
 * Coordinates the Ai-owned inbox/Turn/Run/wake -> reply/delivery bridge for a bound private transcript.
 */
final readonly class BridgeAssistantTranscript
{
    public function __construct(
        private AssistantTranscriptBridgePort $bridge,
        private TenantContext $tenant,
    ) {}

    public function acceptReceipt(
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
        if (DB::transactionLevel() !== 0) {
            throw new DomainException('TRANSCRIPT_BRIDGE_INTAKE_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($sourceWatermark < 1 || trim($idempotencyKey) === '' || trim($requestHash) === '') {
            throw new DomainException('TRANSCRIPT_BRIDGE_INVALID_RECEIPT');
        }

        return $this->bridge->acceptIncomingReceipt(
            schoolId: $schoolId,
            channelRef: $channelRef,
            messageRef: $messageRef,
            actorId: $actorId,
            assistantRef: $assistantRef,
            sourceWatermark: $sourceWatermark,
            idempotencyKey: $idempotencyKey,
            requestHash: $requestHash,
            promptText: $promptText,
        );
    }

    public function advanceToDelivery(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $actorId,
        string $idempotencyKey,
    ): TranscriptBridgeReceipt {
        if (DB::transactionLevel() !== 0) {
            throw new DomainException('TRANSCRIPT_BRIDGE_DELIVERY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);

        return $this->bridge->advanceAndPrepareDelivery(
            schoolId: $schoolId,
            channelRef: $channelRef,
            messageRef: $messageRef,
            actorId: $actorId,
            idempotencyKey: $idempotencyKey,
        );
    }

    public function acknowledgeDelivery(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $idempotencyKey,
        string $deliveryFence,
    ): TranscriptBridgeReceipt {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if (trim($deliveryFence) === '') {
            throw new DomainException('TRANSCRIPT_BRIDGE_FENCE_REQUIRED');
        }

        return $this->bridge->reconcileDeliveryAck(
            schoolId: $schoolId,
            channelRef: $channelRef,
            messageRef: $messageRef,
            idempotencyKey: $idempotencyKey,
            deliveryFence: $deliveryFence,
        );
    }
}
