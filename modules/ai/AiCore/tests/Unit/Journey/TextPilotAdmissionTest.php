<?php

declare(strict_types=1);

use AiCore\Infrastructure\Unavailable\Domain\UnavailableTextPilotAdmission;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('enforces limited pilot admission telemetry gates, rollback readiness, and cohort rollback fencing', function (): void {
    $unavailable = new UnavailableTextPilotAdmission;

    expect(fn () => $unavailable->evaluatePilotAdmission(
        schoolId: 'school-pilot-1',
        learnerId: 'student-p1',
        sessionId: 'sess-p1',
        environment: 'pilot_ru_limited',
        cohortRef: 'cohort-2026-w4',
        telemetrySnapshot: ['goal_telemetry_ready' => true],
    ))->toThrow(CapabilityUnavailable::class, 'pilot_rollout_authorization_and_cohort_not_configured');

    $witness = new SyntheticP09TextJourneyWitnesses;

    $admitted = $witness->evaluatePilotAdmission(
        schoolId: 'school-pilot-1',
        learnerId: 'student-p1',
        sessionId: 'sess-p1',
        environment: 'pilot_ru_limited',
        cohortRef: 'cohort-2026-w4',
        telemetrySnapshot: [
            'goal_telemetry_ready' => true,
            'p95_latency_ms' => 1200,
            'max_latency_ms' => 2500,
            'session_cost_minor' => 180,
            'budget_limit_minor' => 500,
            'safety_gate_ready' => true,
            'rollback_ready' => true,
        ],
    );

    expect($admitted->state)->toBe('pilot_admitted')
        ->and($admitted->rollbackReady)->toBeTrue();

    // Latency breach denies admission
    $denied = $witness->evaluatePilotAdmission(
        schoolId: 'school-pilot-1',
        learnerId: 'student-p1',
        sessionId: 'sess-p2',
        environment: 'pilot_ru_limited',
        cohortRef: 'cohort-2026-w4',
        telemetrySnapshot: [
            'goal_telemetry_ready' => true,
            'p95_latency_ms' => 4100,
            'max_latency_ms' => 2500,
            'session_cost_minor' => 180,
            'budget_limit_minor' => 500,
            'safety_gate_ready' => true,
            'rollback_ready' => true,
        ],
    );
    expect($denied->state)->toBe('pilot_denied')
        ->and($denied->latencySlaMet)->toBeFalse();

    // Trigger cohort rollback and verify subsequent admission is fenced
    $rolledBack = $witness->triggerPilotRollback('school-pilot-1', 'cohort-2026-w4', 'safety_latency_spike', 2);
    expect($rolledBack->state)->toBe('pilot_rolled_back')
        ->and($rolledBack->rollbackEpoch)->toBe(2);

    $afterRollback = $witness->evaluatePilotAdmission(
        schoolId: 'school-pilot-1',
        learnerId: 'student-p1',
        sessionId: 'sess-p3',
        environment: 'pilot_ru_limited',
        cohortRef: 'cohort-2026-w4',
        telemetrySnapshot: [
            'goal_telemetry_ready' => true,
            'p95_latency_ms' => 900,
            'max_latency_ms' => 2500,
            'session_cost_minor' => 100,
            'budget_limit_minor' => 500,
            'safety_gate_ready' => true,
            'rollback_ready' => true,
        ],
    );
    expect($afterRollback->state)->toBe('pilot_rolled_back')
        ->and($afterRollback->reason)->toBe('safety_latency_spike');
});
