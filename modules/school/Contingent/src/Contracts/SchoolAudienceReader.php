<?php

declare(strict_types=1);

namespace Contingent\Contracts;

/**
 * C1.2: roster facts the school publishes for audiences of other services (school.school_audience.*). Ids only,
 * always inside the current school tenant; a class of another school is invisible.
 */
interface SchoolAudienceReader
{
    public function isStudentEnrolled(string $studentId, string $schoolId): bool;

    /** @return list<string> */
    public function classStudentIds(string $classId, bool $includeHistorical): array;

    /** @return list<string> subject teachers and the homeroom teacher (user ids) */
    public function classTeacherUserIds(string $classId): array;

    /** @return list<string> */
    public function schoolStudentIds(string $schoolId): array;

    /** @return list<string> */
    public function schoolStaffUserIds(string $schoolId): array;

    /** @return array{school_id: string, class_id: string, year_is_current: bool}|null null when the class is not in this school */
    public function classArchiveFacts(string $classId): ?array;
}
