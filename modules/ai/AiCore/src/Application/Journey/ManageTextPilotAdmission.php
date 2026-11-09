<?php

declare(strict_types=1);

namespace AiCore\Application\Journey;

use AiCore\Contracts\Journey\TextPilotAdmissionDecision;
use AiCore\Contracts\Journey\TextPilotAdmissionPort;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

/**
 * Evaluates separately authorized limited text pilot admission with goal/latency/cost/safety telemetry
 * and immediate rollback readiness (I46).
 */
final readonly class ManageTextPilotAdmission
{
    public function __construct(
        private TextPilotAdmissionPort $pilot,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, mixed>  $telemetrySnapshot
     */
    public function admitPilotSession(
        string $schoolId,
        string $learnerId,
        string $sessionId,
        string $environment,
        string $cohortRef,
        array $telemetrySnapshot,
    ): TextPilotAdmissionDecision {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if (trim($environment) === '' || trim($cohortRef) === '') {
            throw new DomainException('TEXT_PILOT_ADMISSION_INVALID_SCOPE');
        }

        return $this->pilot->evaluatePilotAdmission(
            schoolId: $schoolId,
            learnerId: $learnerId,
            sessionId: $sessionId,
            environment: $environment,
            cohortRef: $cohortRef,
            telemetrySnapshot: $telemetrySnapshot,
        );
    }

    public function rollbackCohort(
        string $schoolId,
        string $cohortRef,
        string $reason,
        int $rollbackEpoch,
    ): TextPilotAdmissionDecision {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($rollbackEpoch < 1 || trim($reason) === '') {
            throw new DomainException('TEXT_PILOT_ROLLBACK_INVALID_INPUT');
        }

        return $this->pilot->triggerPilotRollback(
            schoolId: $schoolId,
            cohortRef: $cohortRef,
            reason: $reason,
            rollbackEpoch: $rollbackEpoch,
        );
    }
}
