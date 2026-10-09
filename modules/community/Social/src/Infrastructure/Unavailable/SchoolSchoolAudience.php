<?php

declare(strict_types=1);

namespace Social\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Application\Ports\School\SchoolAudience;

/** A2.5: school capability is not available in the community service until pending:C1.2; every call throws before any SQL/IO. */
final class SchoolSchoolAudience implements SchoolAudience
{
    public function isStudentEnrolled(string $studentId, string $schoolId): bool
    {
        throw new CapabilityUnavailable('community.school.school_audience.isStudentEnrolled', 'school', 'pending:C1.2');
    }

    public function classStudentIds(string $classId, bool $includeHistorical): array
    {
        throw new CapabilityUnavailable('community.school.school_audience.classStudentIds', 'school', 'pending:C1.2');
    }

    public function classTeacherUserIds(string $classId): array
    {
        throw new CapabilityUnavailable('community.school.school_audience.classTeacherUserIds', 'school', 'pending:C1.2');
    }

    public function schoolStudentIds(string $schoolId): array
    {
        throw new CapabilityUnavailable('community.school.school_audience.schoolStudentIds', 'school', 'pending:C1.2');
    }

    public function schoolStaffUserIds(string $schoolId): array
    {
        throw new CapabilityUnavailable('community.school.school_audience.schoolStaffUserIds', 'school', 'pending:C1.2');
    }

    public function classArchiveFacts(string $classId): array
    {
        throw new CapabilityUnavailable('community.school.school_audience.classArchiveFacts', 'school', 'pending:C1.2');
    }
}
