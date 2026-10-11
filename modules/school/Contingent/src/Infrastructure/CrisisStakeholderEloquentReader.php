<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Closure;
use Contingent\Application\Ports\Identity\CrisisStakeholderReader;
use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class CrisisStakeholderEloquentReader implements CrisisStakeholderReader
{
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private ParentRelationshipReader|Closure|null $parents = null,
    ) {}

    /** @param list<string> $roles */
    public function recipientUserIds(string $studentId, array $roles): array
    {
        if (in_array('legal_representative', $roles, true)) {
            ServiceCatalog::requireCapability('school.identity.parent_relationships');
        }

        $schoolId = $this->resolveTenant()->key()->storedId() ?? throw new \LogicException('Кризисные получатели требуют школьного контекста.');
        $recipientIds = [];

        foreach ($roles as $role) {
            $recipientIds = match ($role) {
                'legal_representative' => [...$recipientIds, ...($this->resolveParents()->parentsForStudents(studentIds: [$studentId])[$studentId] ?? [])],
                'homeroom_teacher' => [...$recipientIds, ...$this->homeroomTeacherUserIds(studentId: $studentId, schoolId: $schoolId)],
                'director' => [...$recipientIds, ...$this->directorUserIds(schoolId: $schoolId)],
                default => $recipientIds,
            };
        }

        return array_values(array_unique($recipientIds));
    }

    /** @return list<string> */
    private function homeroomTeacherUserIds(string $studentId, string $schoolId): array
    {
        $classId = StudentEnrollment::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'is_active', operator: '=', value: true)
            ->value('class_id');

        if (! is_string($classId) || $classId === '') {
            return [];
        }

        $staffId = SchoolClass::query()
            ->whereKey($classId)
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->value('homeroom_staff_id');

        if (! is_string($staffId) || $staffId === '') {
            return [];
        }

        $userId = SchoolStaff::query()
            ->whereKey($staffId)
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'is_active', operator: '=', value: true)
            ->value('user_id');

        return is_string($userId) && $userId !== '' ? [$userId] : [];
    }

    /** @return list<string> */
    private function directorUserIds(string $schoolId): array
    {
        return TypedArray::stringList(
            SchoolStaff::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->where(DB::raw('lower(position)'), '=', 'director')
                ->pluck('user_id')
        );
    }

    private function resolveTenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function resolveParents(): ParentRelationshipReader
    {
        $dependency = $this->parents;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ParentRelationshipReader::class));
    }
}
