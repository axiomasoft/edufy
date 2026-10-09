<?php

declare(strict_types=1);

namespace Analytics\Contracts;

/**
 * School-owned read capability for Government projections (dashboard rows and the annual contingent snapshot).
 *
 * A2.5: extracted from Government (which queried school tables directly) so school owns the SQL over its tables;
 * Government consumes a local copy of this contract (fail-closed until the school producer is exposed in C1.2).
 */
interface GovernmentSchoolFacts
{
    /**
     * @return array{attendance_rate: float|string|null, avg_mark: float|string|null, students_active_by_class: array<string, int>, classes_count: int, staff_active_count: int}
     */
    public function dailyFacts(string $schoolId, string $day): array;

    /** @return array{id: string, name: string, starts_on: string}|null the academic year covering the date */
    public function academicYearOn(string $schoolId, string $date): ?array;

    /**
     * @return array{students_total: int, students_by_grade: array<string, int>, admissions_count: int, withdrawals_count: int, graduates_count: int, staff_total: int}
     */
    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array;

    /**
     * @return array{certificates_issued_count: int, certificates_with_honors_count: int, staff_by_category: array<string, array<string, int>>}
     */
    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array;
}
