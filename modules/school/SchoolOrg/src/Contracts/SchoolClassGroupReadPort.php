<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Read-only contract port exposing SchoolOrg entities needed by peer school modules without importing internal models. */
interface SchoolClassGroupReadPort
{
    /** @return array{id: string, school_id: string, class_id: ?string, is_active: bool}|null */
    public function findGroup(string $groupId, bool $activeOnly = false): ?array;

    /** @return array{id: string, school_id: string, class_id: ?string, group_id: ?string, teacher_id: ?string}|null */
    public function findSubject(string $subjectId, ?string $schoolId = null): ?array;

    public function teacherTeachesGroup(string $groupId, string $teacherId): bool;

    /** @return list<string> */
    public function teacherUserIdsForClass(string $classId): array;

    /** @return array{id: string, school_id: string, academic_year_id: string, grade: mixed, is_active: bool, homeroom_staff_id: ?string}|null */
    public function findClass(string $classId, ?string $schoolId = null, bool $activeOnly = false): ?array;

    public function classesCountForAcademicYear(string $schoolId, ?string $academicYearId): int;

    /**
     * @param  list<string>  $classIds
     * @return array<string, mixed>
     */
    public function gradesByClassIds(string $schoolId, array $classIds): array;

    /** @return array{id: string, name: string, starts_on: string}|null */
    public function academicYearOn(string $schoolId, string $date): ?array;

    public function isAcademicYearCurrent(string $academicYearId): bool;

    public function schoolTimezone(string $schoolId): string;

    /** @return class-string */
    public function classGroupMemberModelClass(): string;
}
