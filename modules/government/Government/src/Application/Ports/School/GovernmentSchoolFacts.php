<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/**
 * Consumer port over the school facts Government keeps locally (analytics.school_facts.published inputs, school.facts.read backfill):
 * daily dashboard facts and annual contingent counts (Government never queries school tables or the school wire on report open). Daily facts arrive suppressed by the school:
 * students_active_count and students_active_by_class cells may be null, rates are null over a suppressed/empty cohort.
 */
interface GovernmentSchoolFacts
{
    public function dailyFacts(string $schoolId, string $day): array;

    public function academicYearOn(string $schoolId, string $date): ?array;

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array;

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array;

    /**
     * The same reads with their school provenance (completeness, revision, as_of, computed_at, generation).
     *
     * @return array{facts: array<string, mixed>, meta: array<string, mixed>}
     */
    public function contingentCountsWithMeta(string $schoolId, string $snapshotDate, string $yearStart): array;

    /** @return array{facts: array<string, mixed>, meta: array<string, mixed>} */
    public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array;
}
