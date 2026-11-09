<?php

declare(strict_types=1);

namespace AiCore\Contracts\Journey;

interface TextPilotAdmissionPort
{
    /**
     * @param  array<string, mixed>  $telemetrySnapshot
     */
    public function evaluatePilotAdmission(
        string $schoolId,
        string $learnerId,
        string $sessionId,
        string $environment,
        string $cohortRef,
        array $telemetrySnapshot,
    ): TextPilotAdmissionDecision;

    public function triggerPilotRollback(
        string $schoolId,
        string $cohortRef,
        string $reason,
        int $rollbackEpoch,
    ): TextPilotAdmissionDecision;
}
