<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\School\SchoolClassData;
use Messenger\Application\Ports\School\SchoolClassReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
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
