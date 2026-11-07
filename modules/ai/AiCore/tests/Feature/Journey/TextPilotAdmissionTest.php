<?php

declare(strict_types=1);

use AiCore\Application\Journey\ManageTextPilotAdmission;
use AiCore\Contracts\Journey\TextPilotAdmissionPort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('evaluates limited text pilot admission and immediate cohort rollback under tenant isolation on guarded PG16', function (): void {
    $school = aiLifecycleSchool();
    $studentId = (string) Str::uuid7();
    $witness = new SyntheticP09TextJourneyWitnesses;
    app()->instance(TextPilotAdmissionPort::class, $witness);

    aiInSchool($school->id, function () use ($school, $studentId): void {
        $service = app(ManageTextPilotAdmission::class);

        $admitted = $service->admitPilotSession(
            schoolId: $school->id,
            learnerId: $studentId,
            sessionId: 'sess-pilot-pg16',
            environment: 'pilot_ru_limited',
            cohortRef: 'cohort-pg16-1',
            telemetrySnapshot: [
                'goal_telemetry_ready' => true,
                'p95_latency_ms' => 1100,
                'max_latency_ms' => 2500,
                'session_cost_minor' => 120,
                'budget_limit_minor' => 400,
                'safety_gate_ready' => true,
                'rollback_ready' => true,
            ],
        );

        expect($admitted->state)->toBe('pilot_admitted');

        $rolledBack = $service->rollbackCohort($school->id, 'cohort-pg16-1', 'operator_emergency_rollback', 3);
        expect($rolledBack->state)->toBe('pilot_rolled_back')
            ->and($rolledBack->rollbackEpoch)->toBe(3);
    });
});
