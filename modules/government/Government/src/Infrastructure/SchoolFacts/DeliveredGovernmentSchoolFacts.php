<?php

declare(strict_types=1);

namespace Government\Infrastructure\SchoolFacts;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\SchoolFacts\SchoolFactInputs;
use Government\Application\SchoolFacts\SchoolSourceCoverage;

/** Reads only complete delivered inputs (analytics.school_facts.published, school.facts.read backfill); incomplete inputs fail closed. */
final readonly class DeliveredGovernmentSchoolFacts implements GovernmentSchoolFacts
{
    /** @param \Closure(): int $minCell */
    public function __construct(
        private SchoolFactInputs $inputs,
        private LocalGovernmentSchoolFacts $local,
        private \Closure $minCell,
    ) {}

    public function dailyFacts(string $schoolId, string $day): array
    {
        $result = $this->complete($schoolId, 'daily_dashboard', $day, $day);
        if ($result === null || $result['meta']['suppression']['min_cell'] < max(1, min(100, ($this->minCell)()))) {
            throw $this->incomplete('daily_dashboard');
        }

        return [...$result['facts'], 'source_provenance' => $result['meta']];
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        return ($this->complete($schoolId, 'academic_year', $date, $date) ?? throw $this->incomplete('academic_year'))['facts'];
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
        return $this->complete($schoolId, 'contingent_counts', $yearStart, $snapshotDate) ?? throw $this->incomplete('contingent_counts');
    }

    public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        if ($this->complete($schoolId, 'academic_year', $snapshotDate, $snapshotDate) !== null
            && ($report = $this->complete($schoolId, 'report_counts', $yearStart, $snapshotDate)) !== null
            && isset($report['facts']['gia_participants_count'], $report['facts']['gia_passed_count'])) {
            return $this->local->reportCountsWithMeta($schoolId, $academicYearId, $snapshotDate, $yearStart);
        }

        throw $this->incomplete('report_counts');
    }

    private function incomplete(string $form): CapabilityUnavailable
    {
        return new CapabilityUnavailable('government.school.fact_inputs.'.$form, 'school', 'local_facts_incomplete');
    }

    private function complete(string $schoolId, string $form, string $from, string $to): ?array
    {
        $result = $this->inputs->read($schoolId, $form, $from, $to);

        return SchoolSourceCoverage::proves($result['meta'], $schoolId, $form, $from, $to) ? $result : null;
    }
}
