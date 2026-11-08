<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Contracts\ChatomDriverQualificationPort;
use Messenger\Contracts\ChatomQualificationDecision;

final class UnavailableChatomDriverQualification implements ChatomDriverQualificationPort
{
    public function verifyKnowledgeCitationPin(
        string $space,
        string $channelRef,
        string $viewerId,
        string $sourceKey,
        ?int $pinnedRevision,
    ): ChatomQualificationDecision {
        throw new CapabilityUnavailable('community.chatom.driver_qualification', 'community', 'compatible_chatom_capability_not_configured');
    }

    public function verifyOptimisticRetryEnvelope(
        string $space,
        string $channelRef,
        string $clientKey,
        array $payload,
    ): ChatomQualificationDecision {
        throw new CapabilityUnavailable('community.chatom.driver_qualification', 'community', 'compatible_chatom_capability_not_configured');
    }

    public function verifyHydrationTokenFence(
        string $channelRef,
        int $activeToken,
        int $completingToken,
        string $lifecycleEvent,
    ): ChatomQualificationDecision {
        throw new CapabilityUnavailable('community.chatom.driver_qualification', 'community', 'compatible_chatom_capability_not_configured');
    }

    public function verifyPushPrivacyGate(
        string $channelRef,
        string $messageRef,
        string $recipientId,
        string $messageStatus,
        string $presenceState,
    ): ChatomQualificationDecision {
        throw new CapabilityUnavailable('community.chatom.driver_qualification', 'community', 'compatible_chatom_capability_not_configured');
    }
}
