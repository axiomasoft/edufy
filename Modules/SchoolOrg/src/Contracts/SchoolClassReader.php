<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolClassReader
{
    public function get(string $classId): ?SchoolClassData;

    /** Returns the unambiguous immediately following school year, using calendar dates. */
    public function nextAcademicYearId(string $academicYearId): ?string;

    public function maxActiveGrade(string $schoolId): ?int;
}
