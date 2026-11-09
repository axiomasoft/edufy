<?php

declare(strict_types=1);

namespace AiCore\Contracts\Journey;

interface TextJourneyRecoveryPort
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function qualifySafetyAndRecoveryMatrix(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $scenario,
        array $context = [],
    ): TextJourneyRecoveryDecision;

    public function recoverInterruptedTurn(
        string $schoolId,
        string $sessionId,
        string $executionId,
        string $invocationId,
        int $executorEpoch,
        string $requestHash,
        string $consentStatus = 'active',
        string $usageCertainty = 'actual',
    ): TextJourneyRecoveryDecision;
}
