<?php

declare(strict_types=1);

namespace Government\Infrastructure\SchoolFacts;

use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\SchoolFacts\SchoolFactInputs;
use LogicException;

/** Prepared report input adapter. Missing local inputs fail closed, without owner IO. */
final readonly class LocalGovernmentSchoolFacts implements GovernmentSchoolFacts
{
    public function __construct(private SchoolFactInputs $inputs) {}

    public function dailyFacts(string $schoolId, string $day): array
    {
        $result = $this->inputs->read($schoolId, 'daily_dashboard', $day, $day);

        return [...$result['facts'], 'source_provenance' => $result['meta']];
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        return $this->inputs->read($schoolId, 'academic_year', $date, $date)['facts'];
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
        return $this->inputs->read($schoolId, 'contingent_counts', $yearStart, $snapshotDate);
    }

    public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        // The published report variant identifies its year by period, not academic_year_id.
        $year = $this->academicYearOn($schoolId, $snapshotDate);
        if (($year['id'] ?? null) !== $academicYearId || ($year['starts_on'] ?? null) !== $yearStart) {
            throw new LogicException('Report facts do not belong to the requested academic year.');
        }

        return $this->inputs->read($schoolId, 'report_counts', $yearStart, $snapshotDate);
    }
}
