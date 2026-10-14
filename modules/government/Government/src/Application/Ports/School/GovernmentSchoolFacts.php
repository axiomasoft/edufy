<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/**
 * A2.5 consumer port of school.government_school_facts.* (served by school since C1.2): daily dashboard facts and annual
 * contingent counts (Government no longer queries school tables). Daily facts arrive suppressed by the school:
 * students_active_count and students_active_by_class cells may be null, rates are null over a suppressed/empty cohort.
 */
interface GovernmentSchoolFacts
{
    public function dailyFacts(string $schoolId, string $day): array;

    public function academicYearOn(string $schoolId, string $date): ?array;

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array;

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array;

    /**
     * C2.2: the same reads with their school provenance (completeness, revision, as_of, computed_at, generation).
     *
     * @return array{facts: array<string, mixed>, meta: array{completeness: string, revision: string, as_of: string, computed_at: string, generation: int}}
     */
    public function contingentCountsWithMeta(string $schoolId, string $snapshotDate, string $yearStart): array;

    /** @return array{facts: array<string, mixed>, meta: array{completeness: string, revision: string, as_of: string, computed_at: string, generation: int}} */
    public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array;
}
