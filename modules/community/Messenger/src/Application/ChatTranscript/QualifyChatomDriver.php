<?php

declare(strict_types=1);

namespace Messenger\Application\ChatTranscript;

use DomainException;
use Messenger\Contracts\ChatomDriverQualificationPort;
use Messenger\Contracts\ChatomQualificationDecision;

/**
 * Verifies changed incoming Chatom 0.2.0 capability contracts (pinned knowledge citations,
 * optimistic retry dedup, hydration lifecycle token fencing, and push/privacy conformance).
 */
final readonly class QualifyChatomDriver
{
    public function __construct(
        private ChatomDriverQualificationPort $qualification,
    ) {}

    public function checkCitationPin(
        string $space,
        string $channelRef,
        string $viewerId,
        string $sourceKey,
        ?int $pinnedRevision,
    ): ChatomQualificationDecision {
        if ($pinnedRevision !== null && $pinnedRevision < 1) {
            throw new DomainException('CHATOM_CITATION_PIN_MUST_BE_POSITIVE');
        }

        return $this->qualification->verifyKnowledgeCitationPin(
            space: $space,
            channelRef: $channelRef,
            viewerId: $viewerId,
            sourceKey: $sourceKey,
            pinnedRevision: $pinnedRevision,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function checkOptimisticRetry(
        string $space,
        string $channelRef,
        string $clientKey,
        array $payload,
    ): ChatomQualificationDecision {
        return $this->qualification->verifyOptimisticRetryEnvelope(
            space: $space,
            channelRef: $channelRef,
            clientKey: $clientKey,
            payload: $payload,
        );
    }

    public function checkHydrationFence(
        string $channelRef,
        int $activeToken,
        int $completingToken,
        string $lifecycleEvent,
    ): ChatomQualificationDecision {
        return $this->qualification->verifyHydrationTokenFence(
            channelRef: $channelRef,
            activeToken: $activeToken,
            completingToken: $completingToken,
            lifecycleEvent: $lifecycleEvent,
        );
    }

    public function checkPushPrivacy(
        string $channelRef,
        string $messageRef,
        string $recipientId,
        string $messageStatus,
        string $presenceState,
    ): ChatomQualificationDecision {
        return $this->qualification->verifyPushPrivacyGate(
            channelRef: $channelRef,
            messageRef: $messageRef,
            recipientId: $recipientId,
            messageStatus: $messageStatus,
            presenceState: $presenceState,
        );
    }
}
