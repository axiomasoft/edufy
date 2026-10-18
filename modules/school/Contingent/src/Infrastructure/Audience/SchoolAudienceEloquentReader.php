<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Audience;

use Contingent\Contracts\SchoolAudienceReader;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Support\ModelSnapshot;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\SchoolClass;

/**
 * school-local roster reads behind school.school_audience.* (the queries community ran against school tables
 * before service separation). Tenant-scoped models only: the caller's school scope decides what is visible.
 */
final readonly class SchoolAudienceEloquentReader implements SchoolAudienceReader
{
    private const array ENROLLED_STATUSES = ['active', 'academic_leave'];

    public function isStudentEnrolled(string $studentId, string $schoolId): bool
    {
        return SchoolEnrollment::query()->where('student_id', $studentId)->where('school_id', $schoolId)
            ->whereIn('status', self::ENROLLED_STATUSES)->exists()
            || StudentEnrollment::query()->where('student_id', $studentId)->where('school_id', $schoolId)
                ->where('is_active', true)->exists();
    }

    public function classStudentIds(string $classId, bool $includeHistorical): array
    {
        $query = StudentEnrollment::query()->where('class_id', $classId);
        if (! $includeHistorical) {
            $query->where('is_active', true);
        }

        return self::unique($query->pluck('student_id')->all());
    }

    public function classTeacherUserIds(string $classId): array
    {
        $class = SchoolClass::query()->whereKey($classId)->first(['id', 'homeroom_staff_id']);
        if ($class === null) {
            return [];
        }
        $teachers = ClassSubject::query()->where('class_id', $classId)->whereNotNull('teacher_id')->pluck('teacher_id')->all();
        $homeroom = $class->getAttribute('homeroom_staff_id');
        if (is_string($homeroom)) {
            $teachers[] = SchoolStaff::query()->whereKey($homeroom)->value('user_id');
        }

        return self::unique(array_filter($teachers, is_string(...)));
    }

    public function schoolStudentIds(string $schoolId): array
    {
        return self::unique([
            ...SchoolEnrollment::query()->where('school_id', $schoolId)->whereIn('status', self::ENROLLED_STATUSES)->pluck('student_id')->all(),
            ...StudentEnrollment::query()->where('school_id', $schoolId)->where('is_active', true)->pluck('student_id')->all(),
        ]);
    }

    public function schoolStaffUserIds(string $schoolId): array
    {
        return self::unique(SchoolStaff::query()->where('school_id', $schoolId)->where('is_active', true)->pluck('user_id')->all());
    }

    public function classArchiveFacts(string $classId): ?array
    {
        $class = SchoolClass::query()->whereKey($classId)->first(['id', 'school_id', 'academic_year_id']);
        if ($class === null) {
            return null;
        }
        $current = AcademicYear::query()->whereKey($class->getAttribute('academic_year_id'))->value('is_current');

        return ['school_id' => (string) $class->school_id, 'class_id' => (string) $class->id, 'year_is_current' => (bool) $current];
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    private static function unique(array $ids): array
    {
        $ids = array_values(array_unique(ModelSnapshot::stringList($ids)));
        sort($ids);

        return $ids;
    }
}
