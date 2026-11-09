<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface StudentAcademicRecordReader
{
    public function forStudent(string $studentId): StudentAcademicRecord;

    public function hasOpenAcademicDebt(string $studentId, string $academicYearId): bool;

    public function earliestOpenAcademicDebtDeadline(string $studentId, string $academicYearId): ?string;

    /** True only for a non-empty set of debts, all liquidated, in the current school and specified source year. */
    public function allAcademicDebtsLiquidated(string $studentId, string $academicYearId): bool;

    /** @param list<string> $resolutions */
    public function hasExpiredAcademicDebt(string $studentId, string $academicYearId, array $resolutions): bool;
}
