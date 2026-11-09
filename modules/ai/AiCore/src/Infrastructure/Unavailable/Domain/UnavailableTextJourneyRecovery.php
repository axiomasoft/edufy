<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Journey\TextJourneyRecoveryDecision;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableTextJourneyRecovery implements TextJourneyRecoveryPort
{
    public function qualifySafetyAndRecoveryMatrix(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $scenario,
        array $context = [],
    ): TextJourneyRecoveryDecision {
        throw new CapabilityUnavailable('ai.journey.text_recovery', 'ai', 'qualification_campaign_and_live_test_inputs_not_configured');
    }

    public function recoverInterruptedTurn(
        string $schoolId,
        string $sessionId,
        string $executionId,
        string $invocationId,
        int $executorEpoch,
        string $requestHash,
        string $consentStatus = 'active',
        string $usageCertainty = 'actual',
    ): TextJourneyRecoveryDecision {
        throw new CapabilityUnavailable('ai.journey.text_recovery', 'ai', 'qualification_campaign_and_live_test_inputs_not_configured');
    }
}
