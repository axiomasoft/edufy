<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Domain\Models\ParentLink;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Identity\Contracts\SchoolMembershipData;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\TenantContext;
use SchoolOrg\Contracts\HomeroomClassReader;

final readonly class SchoolMembershipEloquentReader implements SchoolMembershipReader
{
    public function __construct(private TenantContext $tenant, private HomeroomClassReader $classes) {}

    public function schoolIds(string $userId): array
    {
        // Поимённое исключение TenantSqlGuard: только каталог школ данного аккаунта,
        // фиксированные SELECT без строк ПДн. Этот список никогда не резолвит контекст.
        $schoolIds = DB::table('idt_school_enrollments')->where(column: 'student_id', operator: '=', value: $userId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->distinct()->pluck('school_id')->all();
        $schoolIds = [...$schoolIds, ...DB::table('idt_student_enrollments')->where(column: 'student_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id')->all()];
        $schoolIds = [...$schoolIds, ...DB::table('idt_school_staff')->where(column: 'user_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id')->all()];
        $children = ParentLink::query()->where(column: 'parent_id', operator: '=', value: $userId)->pluck('student_id')->all();
        if ($children !== []) {
            $schoolIds = [...$schoolIds, ...DB::table('idt_school_enrollments')->whereIn(column: 'student_id', values: $children)->whereIn(column: 'status', values: ['active', 'academic_leave'])->distinct()->pluck('school_id')->all()];
            $schoolIds = [...$schoolIds, ...DB::table('idt_student_enrollments')->whereIn(column: 'student_id', values: $children)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id')->all()];
        }
        $schoolIds = array_values(array_unique($schoolIds));
        sort($schoolIds);

        return $schoolIds;
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        $this->tenant->assertSchool($schoolId);
        $student = SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $userId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()
            || StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->exists();
        $children = ParentLink::query()->where(column: 'parent_id', operator: '=', value: $userId)->pluck('student_id')->all();
        $parent = $children !== [] && (SchoolEnrollment::query()->whereIn(column: 'student_id', values: $children)->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()
            || StudentEnrollment::query()->whereIn(column: 'student_id', values: $children)->where(column: 'is_active', operator: '=', value: true)->exists());
        $staff = SchoolStaff::query()->where(column: 'user_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->get(['id', 'position']);
        // Даже неизвестная должность — членство; она не даёт fallback платформенной роли.
        $positions = $staff->map(fn ($row): string => strtolower((string) $row->position))->all();
        $teacherIds = $staff->filter(fn ($row): bool => strtolower((string) $row->position) === 'teacher')->pluck('id')->all();

        return new SchoolMembershipData(student: $student, parent: $parent, positions: $positions, homeroomClassIds: $teacherIds === [] ? [] : $this->classes->forStaff($teacherIds));
    }

    public function activeStaffUserIds(): array
    {
        return SchoolStaff::query()
            ->where(column: 'school_id', operator: '=', value: $this->tenant->schoolId())
            ->where(column: 'is_active', operator: '=', value: true)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->all();
    }
}
