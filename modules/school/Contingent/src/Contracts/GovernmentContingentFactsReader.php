<?php

declare(strict_types=1);

namespace Contingent\Contracts;

/** Read-only contract port exposing contingent counts for school analytics and government reporting. */
interface GovernmentContingentFactsReader
{
    /** @return array<string, int> */
    public function activeClassCounts(string $schoolId, string $day): array;

    public function activeStaffCount(string $schoolId, string $snapshotDate): int;

    /**
     * @return array{
     *     students_total: int,
     *     class_ids: list<string>,
     *     admissions_count: int,
     *     withdrawals_count: int,
     *     graduates_count: int,
     *     staff_total: int
     * }
     */
    public function contingentSnapshot(string $schoolId, string $snapshotDate, string $yearStart): array;

    /**
     * @return array{
     *     certificates_issued_count: int,
     *     certificates_with_honors_count: int,
     *     staff_by_category: array{qualification_category: array<string, int>, education_level: array<string, int>}
     * }
     */
    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array;
}
