<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Journey\TextPilotAdmissionDecision;
use AiCore\Contracts\Journey\TextPilotAdmissionPort;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableTextPilotAdmission implements TextPilotAdmissionPort
{
    public function evaluatePilotAdmission(
        string $schoolId,
        string $learnerId,
        string $sessionId,
        string $environment,
        string $cohortRef,
        array $telemetrySnapshot,
    ): TextPilotAdmissionDecision {
        throw new CapabilityUnavailable('ai.journey.text_pilot_admission', 'ai', 'pilot_rollout_authorization_and_cohort_not_configured');
    }

    public function triggerPilotRollback(
        string $schoolId,
        string $cohortRef,
        string $reason,
        int $rollbackEpoch,
    ): TextPilotAdmissionDecision {
        throw new CapabilityUnavailable('ai.journey.text_pilot_admission', 'ai', 'pilot_rollout_authorization_and_cohort_not_configured');
    }
}
