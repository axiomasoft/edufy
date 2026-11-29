<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Consumer-owned read port for class archive & audience facts supplied by Contingent. */
interface SchoolAudienceReader
{
    public function isStudentEnrolled(string $studentId, string $schoolId): bool;

    /** @return list<string> */
    public function classStudentIds(string $classId, bool $includeHistorical): array;

    /** @return list<string> */
    public function classTeacherUserIds(string $classId): array;

    /** @return list<string> */
    public function schoolStudentIds(string $schoolId): array;

    /** @return list<string> */
    public function schoolStaffUserIds(string $schoolId): array;

    /** @return array{school_id: string, class_id: string, year_is_current: bool}|null */
    public function classArchiveFacts(string $classId): ?array;
}
