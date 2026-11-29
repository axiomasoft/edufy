<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\SchoolOrg;

use Contingent\Contracts\SchoolAudienceReader as ContingentAudience;
use SchoolOrg\Contracts\SchoolAudienceReader;

final readonly class SchoolAudienceAdapter implements SchoolAudienceReader
{
    public function __construct(private ContingentAudience $audience) {}

    public function isStudentEnrolled(string $studentId, string $schoolId): bool
    {
        return $this->audience->isStudentEnrolled($studentId, $schoolId);
    }

    public function classStudentIds(string $classId, bool $includeHistorical): array
    {
        return $this->audience->classStudentIds($classId, $includeHistorical);
    }

    public function classTeacherUserIds(string $classId): array
    {
        return $this->audience->classTeacherUserIds($classId);
    }

    public function schoolStudentIds(string $schoolId): array
    {
        return $this->audience->schoolStudentIds($schoolId);
    }

    public function schoolStaffUserIds(string $schoolId): array
    {
        return $this->audience->schoolStaffUserIds($schoolId);
    }

    public function classArchiveFacts(string $classId): ?array
    {
        return $this->audience->classArchiveFacts($classId);
    }
}
