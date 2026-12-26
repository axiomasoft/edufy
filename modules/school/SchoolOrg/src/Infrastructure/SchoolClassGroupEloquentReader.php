<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Edufy\Kernel\Support\ModelSnapshot;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class SchoolClassGroupEloquentReader implements SchoolClassGroupReadPort
{
    public function findGroup(string $groupId, bool $activeOnly = false): ?array
    {
        $query = ClassGroup::query()->whereKey($groupId);
        if ($activeOnly) {
            $query->where('is_active', true);
        }
        $group = $query->first();
        if ($group === null) {
            return null;
        }

        return [
            'id' => (string) $group->id,
            'school_id' => (string) $group->school_id,
            'class_id' => $group->class_id === null ? null : (string) $group->class_id,
            'is_active' => (bool) $group->is_active,
        ];
    }

    public function findSubject(string $subjectId, ?string $schoolId = null): ?array
    {
        $query = ClassSubject::query()->whereKey($subjectId);
        if ($schoolId !== null) {
            $query->where(column: 'school_id', operator: '=', value: $schoolId);
        }
        $subject = $query->first();
        if ($subject === null) {
            return null;
        }

        return [
            'id' => (string) $subject->id,
            'school_id' => (string) $subject->school_id,
            'class_id' => $subject->class_id === null ? null : (string) $subject->class_id,
            'group_id' => $subject->group_id === null ? null : (string) $subject->group_id,
            'teacher_id' => $subject->teacher_id === null ? null : (string) $subject->teacher_id,
        ];
    }

    public function teacherTeachesGroup(string $groupId, string $teacherId): bool
    {
        return ClassSubject::query()->where('group_id', $groupId)->where('teacher_id', $teacherId)->exists();
    }

    public function teacherUserIdsForClass(string $classId): array
    {
        return ModelSnapshot::stringList(
            ClassSubject::query()->where('class_id', $classId)->whereNotNull('teacher_id')->pluck('teacher_id')->all(),
        );
    }

    public function findClass(string $classId, ?string $schoolId = null, bool $activeOnly = false): ?array
    {
        $query = SchoolClass::query()->whereKey($classId);
        if ($schoolId !== null) {
            $query->where(column: 'school_id', operator: '=', value: $schoolId);
        }
        if ($activeOnly) {
            $query->where('is_active', true);
        }
        $class = $query->first();
        if ($class === null) {
            return null;
        }

        $homeroom = $class->getAttribute('homeroom_staff_id');

        return [
            'id' => (string) $class->id,
            'school_id' => (string) $class->school_id,
            'academic_year_id' => (string) $class->academic_year_id,
            'grade' => $class->getAttribute('grade'),
            'is_active' => (bool) $class->is_active,
            'homeroom_staff_id' => is_string($homeroom) && $homeroom !== '' ? $homeroom : null,
        ];
    }

    public function classesCountForAcademicYear(string $schoolId, ?string $academicYearId): int
    {
        return SchoolClass::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where('academic_year_id', $academicYearId)
            ->count();
    }

    public function gradesByClassIds(string $schoolId, array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }

        return SchoolClass::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereIn('id', $classIds)
            ->pluck('grade', 'id')
            ->all();
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        $year = AcademicYear::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'starts_on', operator: '<=', value: $date)
            ->where(column: 'ends_on', operator: '>=', value: $date)
            ->first();

        return $year === null ? null : [
            'id' => (string) $year->id,
            'name' => (string) $year->name,
            'starts_on' => $year->starts_on->toDateString(),
        ];
    }

    public function isAcademicYearCurrent(string $academicYearId): bool
    {
        return (bool) AcademicYear::query()->whereKey($academicYearId)->value('is_current');
    }

    public function schoolTimezone(string $schoolId): string
    {
        $school = School::query()->findOrFail($schoolId);

        return (string) $school->timezone;
    }

    public function classGroupMemberModelClass(): string
    {
        return ClassGroupMember::class;
    }
}
