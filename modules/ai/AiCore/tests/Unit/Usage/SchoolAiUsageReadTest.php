<?php

declare(strict_types=1);

use AiCore\Application\Usage\ReadSchoolAiUsage;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableAgentRuntimeUsageFeed;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableProviderMonetaryCost;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableSchoolAiUsageReadAuthority;
use AiCore\Tests\Support\SyntheticSchoolAiUsageStubs;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Auth\Access\AuthorizationException;

it('fails closed on default Unavailable stubs for azguard, agentools, and billium', function (): void {
    $azguard = new UnavailableSchoolAiUsageReadAuthority;
    $agentools = new UnavailableAgentRuntimeUsageFeed;
    $billium = new UnavailableProviderMonetaryCost;

    expect(fn () => $azguard->authorizeSchoolPeriodRead('school', 'cred-1', 'school-1', '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z'))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => $agentools->readSchoolPeriodUsage('school-1', '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z'))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => $billium->resolveExecutionMonetaryCost('school-1', 'exec-1', 'gpt-4o-mini', 100, 50))
        ->toThrow(CapabilityUnavailable::class);
});

it('enforces azguard authority before reading agentools feed and reconciles revisions and unknown billium costs', function (): void {
    $stubs = new SyntheticSchoolAiUsageStubs;
    $service = new ReadSchoolAiUsage($stubs, $stubs, $stubs);

    $schoolA = '0195f3c0-0000-7000-8000-000000000001';
    $schoolB = '0195f3c0-0000-7000-8000-000000000002';
    $stubs->grantReadCredential('cred-school-a', 'actor-1', $schoolA, allowPersonDimensions: false);
    $stubs->grantReadCredential('cred-revoked', 'actor-2', $schoolA, allowPersonDimensions: false, revoked: true);

    // Unauthorized/null/revoked/cross-school calls must fail BEFORE reading the runtime feed.
    expect(fn () => $service->read('school', null, $schoolA, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $service->read('school', 'cred-revoked', $schoolA, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $service->read('school', 'cred-school-a', $schoolB, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z'))
        ->toThrow(AuthorizationException::class);
    expect($stubs->feedReadsCount)->toBe(0);

    // Seed revisions: exec-1 has revision 1 and replacement revision 2 (must not sum old+new);
    // exec-2 is retracted (must be excluded); exec-3 has released/null confirmed credits (still counted once in usage!).
    $stubs->seedSchoolFeed($schoolA, [
        [
            'execution_id' => 'exec-1',
            'revision' => 1,
            'status' => 'active',
            'classification' => 'school_metered',
            'agent_code' => 'tutor',
            'model' => 'gpt-4o-mini',
            'tokens_in' => 100,
            'tokens_out' => 40,
            'latency_ms' => 300,
            'estimated_credits' => '1.0000',
            'confirmed_credits' => '1.0000',
            'initiated_by' => 'user-1',
            'student_id' => 'student-1',
            'student_status' => 'known',
            'completed_at_utc' => '2026-10-10T10:00:00Z',
        ],
        [
            'execution_id' => 'exec-1',
            'revision' => 2,
            'status' => 'active',
            'classification' => 'school_metered',
            'agent_code' => 'tutor',
            'model' => 'gpt-4o-mini',
            'tokens_in' => 120,
            'tokens_out' => 50,
            'latency_ms' => 350,
            'estimated_credits' => '1.2000',
            'confirmed_credits' => '1.2000',
            'initiated_by' => 'user-1',
            'student_id' => 'student-1',
            'student_status' => 'known',
            'completed_at_utc' => '2026-10-10T10:00:00Z',
        ],
        [
            'execution_id' => 'exec-2',
            'revision' => 2,
            'status' => 'retracted',
            'classification' => 'school_metered',
            'agent_code' => 'tutor',
            'model' => 'gpt-4o-mini',
            'tokens_in' => 500,
            'tokens_out' => 500,
            'latency_ms' => 900,
            'estimated_credits' => '5.0000',
            'confirmed_credits' => null,
            'initiated_by' => null,
            'student_id' => null,
            'student_status' => 'unknown',
            'completed_at_utc' => '2026-10-11T10:00:00Z',
        ],
        [
            'execution_id' => 'exec-3',
            'revision' => 1,
            'status' => 'active',
            'classification' => 'school_metered',
            'agent_code' => 'lesson_summary',
            'model' => 'gpt-4o-mini',
            'tokens_in' => 80,
            'tokens_out' => 30,
            'latency_ms' => 250,
            'estimated_credits' => '0.8000',
            'confirmed_credits' => '0.0000',
            'initiated_by' => 'teacher-1',
            'student_id' => null,
            'student_status' => 'not_applicable',
            'completed_at_utc' => '2026-10-12T10:00:00Z',
        ],
    ], coverageStatus: 'complete', frontierRevision: 2, queuedCount: 1, uncertainCount: 0);

    $result = $service->read('school', 'cred-school-a', $schoolA, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z');

    // Because queued_count = 1, coverage_status becomes 'partial' and exact_total_runs is null while known_subtotal is preserved.
    expect($result['coverage_status'])->toBe('partial')
        ->and($result['exact_total_runs'])->toBeNull()
        ->and($result['known_subtotal']['runs_count'])->toBe(2)
        ->and($result['known_subtotal']['tokens_in'])->toBe(200)
        ->and($result['known_subtotal']['tokens_out'])->toBe(80)
        ->and($result['known_subtotal']['latency_ms_total'])->toBe(600)
        ->and($result['known_subtotal']['estimated_credits'])->toBe('2.0000')
        ->and($result['known_subtotal']['confirmed_credits'])->toBe('1.2000')
        ->and($result['known_subtotal']['provider_cost']['status'])->toBe('unknown')
        ->and($result['known_subtotal']['provider_cost']['amount'])->toBeNull()
        ->and($result['by_student_bucket'])->toBe(['known' => 1, 'not_applicable' => 1, 'unknown' => 0])
        ->and($result['items'][0])->not->toHaveKey('student_id')
        ->and($result['items'][0])->not->toHaveKey('initiated_by');
});
