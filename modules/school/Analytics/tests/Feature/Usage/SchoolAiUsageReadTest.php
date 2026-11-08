<?php

declare(strict_types=1);

use Analytics\Application\Ports\Ai\SchoolAiUsageReader;
use Analytics\Application\Usage\ReadSchoolAiUsageSummary;
use Analytics\Infrastructure\Unavailable\Domain\AiSchoolAiUsageReader;
use Analytics\Tests\Support\SyntheticSchoolAiUsageReader;
use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class);

it('binds fail-closed AiSchoolAiUsageReader by default in AnalyticsServiceProvider', function (): void {
    $schoolId = (string) Str::uuid7();

    expect(app(SchoolAiUsageReader::class))->toBeInstanceOf(AiSchoolAiUsageReader::class);
    expect(fn () => app(ReadSchoolAiUsageSummary::class)->summarize(
        $schoolId,
        new DateTimeImmutable('2026-10-15'),
        '2026-10-01T00:00:00Z',
        '2026-11-01T00:00:00Z',
    ))->toThrow(CapabilityUnavailable::class);
});

it('projects school AI usage summary when synthetic SchoolAiUsageReader stub is bound', function (): void {
    $schoolId = (string) Str::uuid7();

    $synthetic = new SyntheticSchoolAiUsageReader;
    $synthetic->seedPeriodSnapshot($schoolId, [
        'school_id' => $schoolId,
        'from_utc' => '2026-10-01T00:00:00Z',
        'to_utc' => '2026-11-01T00:00:00Z',
        'coverage_status' => 'complete',
        'frontier_revision' => 1,
        'exact_total_runs' => 2,
        'known_subtotal' => [
            'runs_count' => 2,
            'tokens_in' => 250,
            'tokens_out' => 90,
            'latency_ms_total' => 500,
            'estimated_credits' => '2.5000',
            'confirmed_credits' => '2.5000',
            'provider_cost' => ['status' => 'unknown', 'amount' => null, 'currency' => null, 'basis' => null],
        ],
        'revisions' => [
            ['execution_id' => 'exec-1', 'revision' => 1, 'predecessor_revision' => null, 'tokens_in' => 150, 'tokens_out' => 50, 'payload_hash' => 'h1'],
            ['execution_id' => 'exec-2', 'revision' => 1, 'predecessor_revision' => null, 'tokens_in' => 100, 'tokens_out' => 40, 'payload_hash' => 'h2'],
        ],
    ]);
    app()->instance(SchoolAiUsageReader::class, $synthetic);
    app()->forgetScopedInstances();

    $summary = app(ReadSchoolAiUsageSummary::class)->summarize(
        $schoolId,
        new DateTimeImmutable('2026-10-15'),
        '2026-10-01T00:00:00Z',
        '2026-11-01T00:00:00Z',
    );

    expect($summary['coverage_status'])->toBe('complete')
        ->and($summary['exact_total_runs'])->toBe(2)
        ->and($summary['known_subtotal']['tokens_in'])->toBe(250)
        ->and($summary['known_subtotal']['provider_cost']['status'])->toBe('unknown');
});
