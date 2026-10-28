<?php

declare(strict_types=1);

namespace Government\Infrastructure\SchoolFacts;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\School\GovernmentSchoolFacts;

/** Prefer complete delivered inputs; offline-only reads fail closed instead of using the legacy owner. */
final readonly class DeliveredGovernmentSchoolFacts implements GovernmentSchoolFacts
{
    /** @param Closure(): GovernmentSchoolFacts $fallback @param Closure(): int $minCell */
    public function __construct(
        private SchoolFactInputs $inputs,
        private LocalGovernmentSchoolFacts $local,
        private Closure $fallback,
        private Closure $minCell,
        private bool $offlineOnly = false,
    ) {}

    public function dailyFacts(string $schoolId, string $day): array
    {
        $result = $this->complete($schoolId, 'daily_dashboard', $day, $day);
        if ($result !== null && $result['meta']['suppression']['min_cell'] >= max(1, min(100, ($this->minCell)()))) {
            return [...$result['facts'], 'source_provenance' => $result['meta']];
        }

        return $this->fallback('daily_dashboard')->dailyFacts($schoolId, $day);
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        $result = $this->complete($schoolId, 'academic_year', $date, $date);

        return $result !== null ? $result['facts'] : $this->fallback('academic_year')->academicYearOn($schoolId, $date);
    }

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        return $this->contingentCountsWithMeta($schoolId, $snapshotDate, $yearStart)['facts'];
    }

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        return $this->reportCountsWithMeta($schoolId, $academicYearId, $snapshotDate, $yearStart)['facts'];
    }

    public function contingentCountsWithMeta(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        return $this->complete($schoolId, 'contingent_counts', $yearStart, $snapshotDate)
            ?? $this->fallback('contingent_counts')->contingentCountsWithMeta($schoolId, $snapshotDate, $yearStart);
    }

    public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        if ($this->complete($schoolId, 'academic_year', $snapshotDate, $snapshotDate) !== null
            && ($report = $this->complete($schoolId, 'report_counts', $yearStart, $snapshotDate)) !== null
            && isset($report['facts']['gia_participants_count'], $report['facts']['gia_passed_count'])) {
            return $this->local->reportCountsWithMeta($schoolId, $academicYearId, $snapshotDate, $yearStart);
        }

        return $this->fallback('report_counts')->reportCountsWithMeta($schoolId, $academicYearId, $snapshotDate, $yearStart);
    }

    private function fallback(string $form): GovernmentSchoolFacts
    {
        if ($this->offlineOnly) {
            throw new CapabilityUnavailable('government.school.fact_inputs.'.$form, 'school', 'local_facts_incomplete');
        }

        return ($this->fallback)();
    }

    private function complete(string $schoolId, string $form, string $from, string $to): ?array
    {
        try {
            $result = $this->inputs->read($schoolId, $form, $from, $to);
        } catch (CapabilityUnavailable $error) {
            if ($this->offlineOnly || $error->operation !== 'government.school.fact_inputs.'.$form) {
                throw $error;
            }

            return null;
        }

        return SchoolSourceCoverage::proves($result['meta'], $schoolId, $form, $from, $to) ? $result : null;
    }
}
