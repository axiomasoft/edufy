<?php

declare(strict_types=1);

namespace Social\Application\Ports\School;

/** A2.5 consumer port (school capability, pending:C1.2): school roster facts for social audiences and class surfaces (replaces direct queries of Contingent/SchoolOrg enrollment, staff, class and academic-year models) */
interface SchoolAudience
{
    public function isStudentEnrolled(string $studentId, string $schoolId): bool;

    public function classStudentIds(string $classId, bool $includeHistorical): array;

    public function classTeacherUserIds(string $classId): array;

    public function schoolStudentIds(string $schoolId): array;

    public function schoolStaffUserIds(string $schoolId): array;

    public function classArchiveFacts(string $classId): array;
}
