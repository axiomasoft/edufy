<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolClassReader (owner: school); disposition pending:C1.1 (A2.5). */
interface SchoolClassReader
{
    public function get(string $classId): ?SchoolClassData;

    /** Returns the unambiguous immediately following school year, using calendar dates. */
    public function nextAcademicYearId(string $academicYearId): ?string;

    public function maxActiveGrade(string $schoolId): ?int;
}
