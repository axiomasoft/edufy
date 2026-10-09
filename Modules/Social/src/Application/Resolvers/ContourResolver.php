<?php

declare(strict_types=1);

namespace Social\Application\Resolvers;

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Identity\Contracts\ParentRelationshipReader;
use Platform\Domain\Models\ModelSnapshot;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class ContourResolver
{
    public function __construct(private ParentRelationshipReader|false|null $parentLinks = null) {}

    /**
     * @return list<string>
     */
    public function classAudience(string $classId, bool $includeHistorical = true): array
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.resolvers.contourresolver.classAudience');
        $class = SchoolClass::query()->findOrFail($classId);
        $studentQuery = StudentEnrollment::query()->where(column: 'class_id', operator: '=', value: $classId);

        if (! $includeHistorical) {
            $studentQuery->where(column: 'is_active', operator: '=', value: true);
        }

        $studentIds = ModelSnapshot::stringList($studentQuery->pluck('student_id')->all());

        $teacherIds = ModelSnapshot::stringList(ClassSubject::query()
            ->where(column: 'class_id', operator: '=', value: $classId)
            ->whereNotNull('teacher_id')
            ->pluck('teacher_id')
            ->all());

        $homeroomStaffId = $class->getAttribute('homeroom_staff_id');
        if (is_string($homeroomStaffId)) {
            $homeroomUserId = SchoolStaff::query()->whereKey($homeroomStaffId)->value('user_id');

            if (is_string($homeroomUserId)) {
                $teacherIds[] = $homeroomUserId;
            }
        }

        $parentIds = $this->parentIdsForStudents($studentIds);

        return $this->uniqueIds([...$studentIds, ...$teacherIds, ...$parentIds]);
    }

    /**
     * @return list<string>
     */
    public function schoolAudience(string $schoolId): array
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.resolvers.contourresolver.schoolAudience');
        $studentIds = ModelSnapshot::stringList(SchoolEnrollment::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereIn(column: 'status', values: ['active', 'academic_leave'])
            ->pluck('student_id')
            ->all());

        $studentIds = ModelSnapshot::stringList([
            ...$studentIds,
            ...ModelSnapshot::stringList(StudentEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->pluck('student_id')
                ->all()),
        ]);

        $staffIds = ModelSnapshot::stringList(SchoolStaff::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'is_active', operator: '=', value: true)
            ->pluck('user_id')
            ->all());

        $parentIds = $this->parentIdsForStudents($studentIds);

        return $this->uniqueIds([...$studentIds, ...$staffIds, ...$parentIds]);
    }

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    private function parentIdsForStudents(array $studentIds): array
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.resolvers.contourresolver.parentIdsForStudents');
        if ($studentIds === []) {
            return [];
        }

        $parentIds = [];
        foreach (\Social\Infrastructure\Composition\OwnerAdmission::resolve($this->parentLinks, \Identity\Contracts\ParentRelationshipReader::class)->parentsForStudents(studentIds: $studentIds) as $ids) {
            $parentIds = [...$parentIds, ...$ids];
        }

        return $parentIds;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function uniqueIds(array $ids): array
    {
        $filtered = array_values(array_unique(array_filter(
            $ids,
            static fn (string $id): bool => $id !== '',
        )));
        sort($filtered);

        return $filtered;
    }
}
