<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Services;

use Government\Infrastructure\Composition\GovernmentAdmission;

use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use DateTimeImmutable;
use Government\Domain\Showcase\GovColumnAllowlist;
use Government\Domain\Showcase\GovSourceRegistry;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class MinistryDashboardBuilder
{
    public function __construct(
        private GovSourceRegistry|\Closure|null $registry = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
        private AggregateSuppressor|\Closure|null $suppressor = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {
        GovernmentAdmission::require('government.school.daily_projection');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buildRow(string $ministryId, string $schoolId, DateTimeImmutable $date): ?array
    {
        GovernmentAdmission::require('government.school.daily_projection');
        $day = $date->format('Y-m-d');
        if (! $this->jurisdiction->schoolInMinistryOn(ministryId: $ministryId, schoolId: $schoolId, date: $day)) {
            return null;
        }

        $build = function () use ($ministryId, $schoolId, $day): array {
            $this->registry->assertRegisterable(modelClass: SchoolAnalyticsDaily::class);
            $this->registry->assertRegisterable(modelClass: StudentEnrollment::class);
            $this->registry->assertRegisterable(modelClass: SchoolClass::class);
            $this->registry->assertRegisterable(modelClass: SchoolStaff::class);

            $analytics = SchoolAnalyticsDaily::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->whereDate(column: 'date', operator: '=', value: $day)
                ->first();

            $byClass = StudentEnrollment::query()
                ->select(columns: ['class_id', DB::raw('COUNT(*) AS active_count')])
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->groupBy('class_id')
                ->get()
                ->mapWithKeys(static fn (StudentEnrollment $row): array => [(string) $row->class_id => ModelSnapshot::intFromScalar($row->getAttribute('active_count'), message: 'Active class count must be numeric.')])
                ->all();

            $studentsActive = array_sum($byClass);
            $classesCount = SchoolClass::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->count();
            $staffActive = SchoolStaff::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->count();

            $suppressed = $this->suppressor->suppressRow(
                studentsActiveCount: $studentsActive,
                byClass: $byClass,
                attendanceRate: $analytics?->attendance_rate,
                avgMark: $analytics?->avg_mark,
            );

            $payload = GovColumnAllowlist::filterPayload([
                'ministry_id' => $ministryId,
                'school_id' => $schoolId,
                'date' => $day,
                'attendance_rate' => $suppressed['attendance_rate'],
                'avg_mark' => $suppressed['avg_mark'],
                'students_active_count' => $suppressed['students_active_count'],
                'students_active_by_class' => $suppressed['students_active_by_class'],
                'classes_count' => $classesCount,
                'staff_active_count' => $staffActive,
            ]);

            return $payload;
        };

        try {
            if ($this->tenant->schoolId() === $schoolId) {
                return $build();
            }
        } catch (\LogicException) {
        }

        return $this->tenant->runForSchool(schoolId: $schoolId, operation: $build);
    }
}
