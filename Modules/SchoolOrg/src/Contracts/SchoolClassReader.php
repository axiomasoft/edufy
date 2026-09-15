<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolClassReader
{
    /** @return array<string, mixed>|null */
    public function get(string $classId): ?array;

    /** Returns the unambiguous immediately following school year, using calendar dates. */
    public function nextAcademicYearId(string $academicYearId): ?string;

    public function maxActiveGrade(string $schoolId): ?int;
}
