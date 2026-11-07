<?php

declare(strict_types=1);

use AiCore\Application\Usage\ReadSchoolAiUsage;
use AiCore\Contracts\Usage\AgentRuntimeUsageFeedPort;
use AiCore\Contracts\Usage\ProviderMonetaryCostPort;
use AiCore\Contracts\Usage\SchoolAiUsageReadAuthorityPort;
use AiCore\Tests\Support\SyntheticSchoolAiUsageStubs;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class);

it('binds fail-closed Unavailable stubs in AiCoreServiceProvider by default for azguard, agentools, and billium', function (): void {
    $schoolId = (string) Str::uuid7();

    expect(fn () => app(ReadSchoolAiUsage::class)->read('school', 'cred-1', $schoolId, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z'))
        ->toThrow(CapabilityUnavailable::class);
});

it('serves school period usage via synthetic azguard/agentools/billium stubs when bound in container', function (): void {
    $stubs = new SyntheticSchoolAiUsageStubs;
    app()->instance(SchoolAiUsageReadAuthorityPort::class, $stubs);
    app()->instance(AgentRuntimeUsageFeedPort::class, $stubs);
    app()->instance(ProviderMonetaryCostPort::class, $stubs);

    $schoolId = (string) Str::uuid7();
    $stubs->grantReadCredential('cred-school', 'actor-1', $schoolId, allowPersonDimensions: true);
    $stubs->seedSchoolFeed($schoolId, [
        [
            'execution_id' => 'exec-100',
            'revision' => 1,
            'status' => 'active',
            'classification' => 'school_metered',
            'agent_code' => 'tutor',
            'model' => 'gpt-4o-mini',
            'tokens_in' => 50,
            'tokens_out' => 25,
            'latency_ms' => 120,
            'estimated_credits' => '0.5000',
            'confirmed_credits' => '0.5000',
            'initiated_by' => null,
            'student_id' => null,
            'student_status' => 'unknown',
            'completed_at_utc' => '2026-10-15T12:00:00Z',
        ],
    ]);
    $stubs->seedMonetaryCost('exec-100', 'known', '1.2500', 'RUB', 'billium_synthetic');

    $summary = app(ReadSchoolAiUsage::class)->read('school', 'cred-school', $schoolId, '2026-10-01T00:00:00Z', '2026-11-01T00:00:00Z');

    expect($summary['coverage_status'])->toBe('complete')
        ->and($summary['exact_total_runs'])->toBe(1)
        ->and($summary['known_subtotal']['provider_cost'])->toBe([
            'status' => 'known',
            'amount' => '1.2500',
            'currency' => 'RUB',
            'basis' => 'billium_synthetic',
        ])
        ->and($summary['by_student_bucket']['unknown'])->toBe(1)
        ->and($summary['items'][0]['student_id'])->toBe('unknown')
        ->and($summary['items'][0]['initiated_by'])->toBe('unknown');
});
