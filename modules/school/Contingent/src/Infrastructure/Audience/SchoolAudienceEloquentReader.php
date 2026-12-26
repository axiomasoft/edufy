<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Audience;

use Contingent\Contracts\SchoolAudienceReader;
use Contingent\Domain\Enums\SchoolEnrollmentStatus;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Support\ModelSnapshot;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;

/**
 * school-local roster reads behind school.school_audience.* (the queries community ran against school tables
 * before service separation). Tenant-scoped models only: the caller's school scope decides what is visible.
 */
final readonly class SchoolAudienceEloquentReader implements SchoolAudienceReader
{
    /** @var list<string> */
    private const array ENROLLED_STATUSES = [
        SchoolEnrollmentStatus::Active->value,
        SchoolEnrollmentStatus::AcademicLeave->value,
    ];

    public function __construct(private ?SchoolClassGroupReadPort $schoolOrg = null) {}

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
        $schoolOrg = $this->schoolOrg ?? app(SchoolClassGroupReadPort::class);
        $class = $schoolOrg->findClass($classId);
        if ($class === null) {
            return [];
        }
        $teachers = $schoolOrg->teacherUserIdsForClass($classId);
        $homeroom = $class['homeroom_staff_id'];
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
        $schoolOrg = $this->schoolOrg ?? app(SchoolClassGroupReadPort::class);
        $class = $schoolOrg->findClass($classId);
        if ($class === null) {
            return null;
        }
        $current = $schoolOrg->isAcademicYearCurrent($class['academic_year_id']);

        return ['school_id' => $class['school_id'], 'class_id' => $class['id'], 'year_is_current' => $current];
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
