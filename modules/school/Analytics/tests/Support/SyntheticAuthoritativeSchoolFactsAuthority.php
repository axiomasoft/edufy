<?php

declare(strict_types=1);

namespace Analytics\Tests\Support;

use Analytics\Contracts\AuthoritativeSchoolFactsAuthority;
use InvalidArgumentException;
use SchoolOrg\Contracts\ReportingCaptureCut;

/**
 * EXPLICIT SYNTHETIC M4-M8 witness for AuthoritativeSchoolFacts tests.
 * Proves local source session, baseline, closure, and capture-invalidation mechanics without claiming live policy.
 */
final class SyntheticAuthoritativeSchoolFactsAuthority implements AuthoritativeSchoolFactsAuthority
{
    /** @var array<string, array<string, string>> */
    private array $baselines = [];

    /** @var array<string, array{completeness: 'complete'|'partial'|'missing'|'unknown_before'|'not_applicable', closed_at_cursor: ?string, gaps: list<string>}> */
    private array $closures = [];

    public string $registrationHash = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    public bool $allowConsumer = true;

    public function assertConsumerAuthorized(string $consumer, string $scope, array $selection): void
    {
        if (! $this->allowConsumer || $consumer !== 'government' || $scope !== 'government.reporting.source_session') {
            throw new InvalidArgumentException('Synthetic M6 policy witness rejected unauthorized consumer or scope.');
        }
    }

    public function setSchoolOpeningBaseline(string $schoolId, string $baselineDate): void
    {
        foreach (['academic_year', 'contingent_counts', 'report_counts', 'gia', 'daily_activity'] as $dataset) {
            $this->baselines[$schoolId][$dataset] = $baselineDate;
        }
    }

    public function setDatasetOpeningBaseline(string $schoolId, string $dataset, ?string $baselineDate): void
    {
        if ($baselineDate === null) {
            unset($this->baselines[$schoolId][$dataset]);

            return;
        }
        $this->baselines[$schoolId][$dataset] = $baselineDate;
    }

    public function closePeriod(
        string $schoolId,
        string $dataset,
        string $from,
        string $to,
        ReportingCaptureCut $cut,
    ): void {
        $key = $this->closureKey($schoolId, $dataset, $from, $to);
        $this->closures[$key] = [
            'completeness' => 'complete',
            'closed_at_cursor' => $cut->cursor,
            'gaps' => [],
        ];
    }

    public function closeAllAnnualPeriods(string $schoolId, string $snapshotDate, ReportingCaptureCut $cut): void
    {
        foreach (['academic_year', 'contingent_counts', 'report_counts', 'gia'] as $dataset) {
            $this->closePeriod($schoolId, $dataset, $snapshotDate, $snapshotDate, $cut);
        }
    }

    public function closeAllDailyPeriods(string $schoolId, string $day, ReportingCaptureCut $cut): void
    {
        foreach (['contingent_counts', 'daily_activity'] as $dataset) {
            $this->closePeriod($schoolId, $dataset, $day, $day, $cut);
        }
    }

    public function revokePeriod(string $schoolId, string $dataset, string $from, string $to, string $gap = 'explicit_closure_revoked'): void
    {
        $key = $this->closureKey($schoolId, $dataset, $from, $to);
        $this->closures[$key] = [
            'completeness' => 'partial',
            'closed_at_cursor' => null,
            'gaps' => [$gap],
        ];
    }

    public function openingBaselineDate(string $schoolId, string $dataset): ?string
    {
        return $this->baselines[$schoolId][$dataset] ?? null;
    }

    public function periodClosure(string $schoolId, string $dataset, string $from, string $to, ReportingCaptureCut $cut): array
    {
        $key = $this->closureKey($schoolId, $dataset, $from, $to);

        return $this->closures[$key] ?? [
            'completeness' => 'partial',
            'closed_at_cursor' => null,
            'gaps' => ['period_not_closed'],
        ];
    }

    public function registrationHash(): string
    {
        return $this->registrationHash;
    }

    public function isSynthetic(): bool
    {
        return true;
    }

    private function closureKey(string $schoolId, string $dataset, string $from, string $to): string
    {
        return "{$schoolId}|{$dataset}|{$from}|{$to}";
    }
}
