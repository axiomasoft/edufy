<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\TextJourneyTranscriptPort;
use Messenger\Contracts\TextJourneyTranscriptReceipt;

final class UnavailableTextJourneyTranscript implements TextJourneyTranscriptPort
{
    public function appendStudentTurnMessage(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $learnerId,
        string $sessionId,
        int $turnSequence,
        string $body,
        string $operationId,
    ): TextJourneyTranscriptReceipt {
        throw new CapabilityUnavailable('community.messenger.text_journey_transcript', 'community', 'admitted_text_journey_deployment_not_configured');
    }

    public function appendAssistantTurnReply(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $sourceMessage,
        string $learnerId,
        string $assistantRef,
        string $sessionId,
        int $turnSequence,
        string $replyBody,
        string $deliveryFence,
    ): TextJourneyTranscriptReceipt {
        throw new CapabilityUnavailable('community.messenger.text_journey_transcript', 'community', 'admitted_text_journey_deployment_not_configured');
    }

    public function readTurnHistory(
        string $schoolId,
        MessengerChannelRef $channel,
        string $learnerId,
        string $sessionId,
        ?int $afterTurnSequence = null,
    ): array {
        throw new CapabilityUnavailable('community.messenger.text_journey_transcript', 'community', 'admitted_text_journey_deployment_not_configured');
    }
}
