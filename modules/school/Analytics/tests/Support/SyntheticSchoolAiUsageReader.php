<?php

declare(strict_types=1);

namespace Analytics\Tests\Support;

use Analytics\Application\Ports\Ai\SchoolAiUsageReader;

/**
 * SYNTHETIC test stub for school/period AI usage reads in Analytics tests.
 */
final class SyntheticSchoolAiUsageReader implements SchoolAiUsageReader
{
    public const string WITNESS_KIND = 'SYNTHETIC_ANALYTICS_AI_USAGE_STUB';

    /** @var array<string, array<string, mixed>> */
    private array $snapshots = [];

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function seedPeriodSnapshot(string $schoolId, array $snapshot): void
    {
        $this->snapshots[$schoolId] = $snapshot;
    }

    public function readPeriod(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        ?string $actorCredential = null,
    ): array {
        return $this->snapshots[$schoolId] ?? [
            'school_id' => $schoolId,
            'from_utc' => $fromUtc,
            'to_utc' => $toUtc,
            'coverage_status' => 'complete',
            'frontier_revision' => 0,
            'exact_total_runs' => 0,
            'known_subtotal' => [
                'runs_count' => 0,
                'tokens_in' => 0,
                'tokens_out' => 0,
                'latency_ms_total' => 0,
                'estimated_credits' => '0.0000',
                'confirmed_credits' => '0.0000',
                'provider_cost' => [
                    'status' => 'unknown',
                    'amount' => null,
                    'currency' => null,
                    'basis' => null,
                ],
            ],
            'revisions' => [],
        ];
    }
}
