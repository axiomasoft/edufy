<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\School\SchoolClassData;
use Messenger\Application\Ports\School\SchoolClassReader;

/** A2.5: school capability is not available in the community service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolSchoolClassReader implements SchoolClassReader
{
    public function get(string $classId): ?SchoolClassData
    {
        throw new CapabilityUnavailable('community.school.school_class_reader.get', 'school', 'pending:community.school.school_class_reader.get');
    }

    public function nextAcademicYearId(string $academicYearId): ?string
    {
        throw new CapabilityUnavailable('community.school.school_class_reader.nextAcademicYearId', 'school', 'pending:community.school.school_class_reader.nextAcademicYearId');
    }

    public function maxActiveGrade(string $schoolId): ?int
    {
        throw new CapabilityUnavailable('community.school.school_class_reader.maxActiveGrade', 'school', 'pending:community.school.school_class_reader.maxActiveGrade');
    }
}
