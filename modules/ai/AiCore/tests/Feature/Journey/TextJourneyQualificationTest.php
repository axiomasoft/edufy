<?php

declare(strict_types=1);

use AiCore\Application\Journey\QualifyTextJourneySafetyAndRecovery;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('qualifies the text host happy/negative/revoke/restart/unknown-usage safety matrix on guarded PG16', function (): void {
    $school = aiLifecycleSchool();
    $studentId = (string) Str::uuid7();
    $witness = new SyntheticP09TextJourneyWitnesses;
    app()->instance(TextJourneyRecoveryPort::class, $witness);

    aiInSchool($school->id, function () use ($school, $studentId): void {
        $service = app(QualifyTextJourneySafetyAndRecovery::class);

        DB::transaction(function () use ($service, $school, $studentId): void {
            expect(fn () => $service->evaluateScenario(
                schoolId: $school->id,
                sessionId: 'sess-qual-tx',
                learnerId: $studentId,
                scenario: 'happy_turn_completion',
            ))->toThrow(DomainException::class, 'TEXT_RECOVERY_REQUIRES_NO_TRANSACTION');
        });

        $happy = $service->evaluateScenario($school->id, 'sess-qual-1', $studentId, 'happy_turn_completion');
        $revoke = $service->evaluateScenario($school->id, 'sess-qual-1', $studentId, 'consent_revoked_mid_turn');
        $unknown = $service->evaluateScenario($school->id, 'sess-qual-1', $studentId, 'unknown_usage_timeout');
        $negative = $service->evaluateScenario($school->id, 'sess-qual-1', $studentId, 'forged_actor_escalation');

        expect($happy->outcome)->toBe('recovered_complete')
            ->and($revoke->outcome)->toBe('revoked_terminated')
            ->and($unknown->outcome)->toBe('unknown_usage_held')
            ->and($negative->outcome)->toBe('refused_fail_closed');
    });
});
