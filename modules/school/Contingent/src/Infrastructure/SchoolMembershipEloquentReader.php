<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Closure;
use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use Contingent\Application\Ports\Identity\SchoolMembershipData;
use Contingent\Application\Ports\Identity\SchoolMembershipReader;
use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\HomeroomClassReader;

final readonly class SchoolMembershipEloquentReader implements SchoolMembershipReader
{
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private HomeroomClassReader|Closure|null $classes = null,
        private ParentRelationshipReader|Closure|null $parentLinks = null,
    ) {}

    /** @return list<string> */
    public function schoolIds(string $userId): array
    {
        return $this->schoolIdsForSubjects($userId, $this->childrenOf(parentId: $userId));
    }

    /** The child IDs have already been resolved through the Identity owner boundary, before any local SQL. */
    private function schoolIdsForSubjects(string $userId, array $children): array
    {
        // Поимённое исключение TenantSqlGuard: только каталог школ данного аккаунта,
        // фиксированные SELECT без строк ПДн. Этот список никогда не резолвит контекст.
        $schoolIds = TypedArray::stringList(DB::table('idt_school_enrollments')->where(column: 'student_id', operator: '=', value: $userId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->distinct()->pluck('school_id'));
        $schoolIds = [...$schoolIds, ...TypedArray::stringList(DB::table('idt_student_enrollments')->where(column: 'student_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id'))];
        $schoolIds = [...$schoolIds, ...TypedArray::stringList(DB::table('idt_school_staff')->where(column: 'user_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id'))];
        if ($children !== []) {
            $schoolIds = [...$schoolIds, ...TypedArray::stringList(DB::table('idt_school_enrollments')->whereIn(column: 'student_id', values: $children)->whereIn(column: 'status', values: ['active', 'academic_leave'])->distinct()->pluck('school_id'))];
            $schoolIds = [...$schoolIds, ...TypedArray::stringList(DB::table('idt_student_enrollments')->whereIn(column: 'student_id', values: $children)->where(column: 'is_active', operator: '=', value: true)->distinct()->pluck('school_id'))];
        }

        return TypedArray::uniqueSortedStrings($schoolIds);
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        TenantKey::assertColumn($this->resolveTenant(), $schoolId);
        $student = SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $userId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()
            || StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->exists();
        $children = $this->childrenOf(parentId: $userId);
        $parent = $children !== [] && (SchoolEnrollment::query()->whereIn(column: 'student_id', values: $children)->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()
            || StudentEnrollment::query()->whereIn(column: 'student_id', values: $children)->where(column: 'is_active', operator: '=', value: true)->exists());
        $staff = SchoolStaff::query()->where(column: 'user_id', operator: '=', value: $userId)->where(column: 'is_active', operator: '=', value: true)->get(['id', 'position']);
        // Даже неизвестная должность — членство; она не даёт fallback платформенной роли.
        $positions = array_values($staff->map(fn ($row): string => strtolower((string) $row->position))->all());
        $teacherIds = TypedArray::stringList($staff->filter(fn ($row): bool => strtolower((string) $row->position) === 'teacher')->pluck('id'));

        return new SchoolMembershipData(student: $student, parent: $parent, positions: $positions, homeroomClassIds: $teacherIds === [] ? [] : $this->resolveClasses()->forStaff(staffIds: $teacherIds));
    }

    /** @return list<string> */
    public function activeStaffUserIds(): array
    {
        return TypedArray::stringList(
            SchoolStaff::query()
                ->where(column: 'school_id', operator: '=', value: $this->resolveTenant()->key()->storedId())
                ->where(column: 'is_active', operator: '=', value: true)
                ->orderBy('user_id')
                ->pluck('user_id')
        );
    }

    /** @return list<string> */
    public function adminDirectorStaffUserIds(): array
    {
        $base = SchoolStaff::query()
            ->where(column: 'school_id', operator: '=', value: $this->resolveTenant()->key()->storedId())
            ->where(column: 'is_active', operator: '=', value: true);

        return TypedArray::uniqueSortedStrings([
            ...TypedArray::stringList((clone $base)->where(DB::raw('lower(position)'), '=', 'admin')->pluck('user_id')),
            ...TypedArray::stringList((clone $base)->where(DB::raw('lower(position)'), '=', 'director')->pluck('user_id')),
        ]);
    }

    private function resolveTenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function resolveClasses(): HomeroomClassReader
    {
        $dependency = $this->classes;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(HomeroomClassReader::class));
    }

    /** Parent links stay with identity. When that port is down, parent-derived membership is denied, not invented. */
    private function childrenOf(string $parentId): array
    {
        try {
            return $this->resolveParentLinks()->studentIdsForParent(parentId: $parentId);
        } catch (CapabilityUnavailable) {
            return [];
        }
    }

    private function resolveParentLinks(): ParentRelationshipReader
    {
        $dependency = $this->parentLinks;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ParentRelationshipReader::class));
    }
}
