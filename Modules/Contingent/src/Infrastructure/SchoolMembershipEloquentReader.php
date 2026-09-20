<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Identity\Contracts\ParentRelationshipReader;
use Identity\Contracts\SchoolMembershipData;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\TenantContext;
use SchoolOrg\Contracts\HomeroomClassReader;

final readonly class SchoolMembershipEloquentReader implements SchoolMembershipReader
{
    public function __construct(private TenantContext $tenant, private HomeroomClassReader $classes, private ParentRelationshipReader $parentLinks) {}

    /** @return list<string> */
    public function schoolIds(string $userId): array
    {
        // Поимённое исключение TenantSqlGuard: только каталог школ данного аккаунта,
        // фиксированные SELECT без строк ПДн. Этот список никогда не резолвит контекст.
        $schoolIds = TypedArray::stringList(DB::table('idt_school_enrollments')->where(column: 'student_id', operator: '=', value: $userId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->distinct()->pluck('school_id'));
        $schoolIds = [...$schoolIds, ...TypedArray::stringList(DB::table('idt_student_enrollments')->where(column: 'student_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id'))];
        $schoolIds = [...$schoolIds, ...TypedArray::stringList(DB::table('idt_school_staff')->where(column: 'user_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id'))];
        $children = $this->parentLinks->studentIdsForParent(parentId: $userId);
        if ($children !== []) {
            $schoolIds = [...$schoolIds, ...TypedArray::stringList(DB::table('idt_school_enrollments')->whereIn(column: 'student_id', values: $children)->whereIn(column: 'status', values: ['active', 'academic_leave'])->distinct()->pluck('school_id'))];
            $schoolIds = [...$schoolIds, ...TypedArray::stringList(DB::table('idt_student_enrollments')->whereIn(column: 'student_id', values: $children)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id'))];
        }

        return TypedArray::uniqueSortedStrings($schoolIds);
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        $this->tenant->assertSchool($schoolId);
        $student = SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $userId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()
            || StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->exists();
        $children = $this->parentLinks->studentIdsForParent(parentId: $userId);
        $parent = $children !== [] && (SchoolEnrollment::query()->whereIn(column: 'student_id', values: $children)->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()
            || StudentEnrollment::query()->whereIn(column: 'student_id', values: $children)->where(column: 'is_active', operator: '=', value: true)->exists());
        $staff = SchoolStaff::query()->where(column: 'user_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->get(['id', 'position']);
        // Даже неизвестная должность — членство; она не даёт fallback платформенной роли.
        $positions = array_values($staff->map(fn ($row): string => strtolower((string) $row->position))->all());
        $teacherIds = TypedArray::stringList($staff->filter(fn ($row): bool => strtolower((string) $row->position) === 'teacher')->pluck('id'));

        return new SchoolMembershipData(student: $student, parent: $parent, positions: $positions, homeroomClassIds: $teacherIds === [] ? [] : $this->classes->forStaff(staffIds: $teacherIds));
    }

    /** @return list<string> */
    public function activeStaffUserIds(): array
    {
        return TypedArray::stringList(
            SchoolStaff::query()
                ->where(column: 'school_id', operator: '=', value: $this->tenant->schoolId())
                ->where(column: 'is_active', operator: '=', value: true)
                ->orderBy('user_id')
                ->pluck('user_id')
        );
    }

    /** @return list<string> */
    public function adminDirectorStaffUserIds(): array
    {
        return TypedArray::stringList(
            SchoolStaff::query()
                ->where(column: 'school_id', operator: '=', value: $this->tenant->schoolId())
                ->where(column: 'is_active', operator: '=', value: true)
                ->where(fn ($query) => $query
                    ->whereRaw('lower(position) = ?', ['admin'])
                    ->orWhereRaw('lower(position) = ?', ['director']))
                ->orderBy('user_id')
                ->pluck('user_id')
        );
    }
}
