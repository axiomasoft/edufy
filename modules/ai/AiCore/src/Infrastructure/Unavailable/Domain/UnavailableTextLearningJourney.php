<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Journey\TextJourneyTurnReceipt;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableTextLearningJourney implements TextLearningJourneyPort
{
    public function admitDeploymentAndStartJourney(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $topicId,
        string $selectionRevision,
        string $profileDigest,
        string $materialDigest,
        string $consentRef,
        string $deploymentId,
    ): TextJourneyTurnReceipt {
        throw new CapabilityUnavailable('ai.journey.text_learning', 'ai', 'approved_deployment_and_provider_credentials_not_configured');
    }

    public function executeStudentTurn(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $channelRef,
        string $messageRef,
        string $operationId,
        int $turnSequence,
        string $studentMessage,
        string $profileDigest,
        string $materialDigest,
        string $consentRef,
        string $deploymentId,
    ): TextJourneyTurnReceipt {
        throw new CapabilityUnavailable('ai.journey.text_learning', 'ai', 'approved_deployment_and_provider_credentials_not_configured');
    }

    public function readJourneyHistoryAndStatus(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $channelRef,
        ?int $afterTurnSequence = null,
    ): array {
        throw new CapabilityUnavailable('ai.journey.text_learning', 'ai', 'approved_deployment_and_provider_credentials_not_configured');
    }

    public function continueJourneySession(
        string $schoolId,
        string $predecessorSessionId,
        string $successorSessionId,
        string $learnerId,
        string $operationId,
        string $selectionRevision,
        string $profileDigest,
        string $materialDigest,
    ): TextJourneyTurnReceipt {
        throw new CapabilityUnavailable('ai.journey.text_learning', 'ai', 'approved_deployment_and_provider_credentials_not_configured');
    }
}
