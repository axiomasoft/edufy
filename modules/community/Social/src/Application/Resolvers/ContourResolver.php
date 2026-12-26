<?php

declare(strict_types=1);

namespace Social\Application\Resolvers;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Social\Application\Ports\Identity\ParentRelationshipReader;
use Social\Application\Ports\School\SchoolAudience;

final readonly class ContourResolver
{
    public function __construct(private ParentRelationshipReader|false|null $parentLinks = null) {}

    /**
     * @return list<string>
     */
    public function classAudience(string $classId, bool $includeHistorical = true): array
    {
        RuntimeOwnerAdmission::requireFor('community.application.resolvers.contourresolver.classAudience', 'community');
        $school = app(SchoolAudience::class);
        $studentIds = ModelSnapshot::stringList($school->classStudentIds(classId: $classId, includeHistorical: $includeHistorical));
        $teacherIds = ModelSnapshot::stringList($school->classTeacherUserIds(classId: $classId));

        $parentIds = $this->parentIdsForStudents($studentIds);

        return $this->uniqueIds([...$studentIds, ...$teacherIds, ...$parentIds]);
    }

    /**
     * @return list<string>
     */
    public function schoolAudience(string $schoolId): array
    {
        RuntimeOwnerAdmission::requireFor('community.application.resolvers.contourresolver.schoolAudience', 'community');
        $school = app(SchoolAudience::class);
        $studentIds = ModelSnapshot::stringList($school->schoolStudentIds(schoolId: $schoolId));
        $staffIds = ModelSnapshot::stringList($school->schoolStaffUserIds(schoolId: $schoolId));

        $parentIds = $this->parentIdsForStudents($studentIds);

        return $this->uniqueIds([...$studentIds, ...$staffIds, ...$parentIds]);
    }

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    private function parentIdsForStudents(array $studentIds): array
    {
        RuntimeOwnerAdmission::requireFor('community.application.resolvers.contourresolver.parentIdsForStudents', 'community');
        if ($studentIds === []) {
            return [];
        }

        $parentIds = [];
        foreach (RuntimeOwnerAdmission::resolveCollaborator($this->parentLinks, ParentRelationshipReader::class)->parentsForStudents(studentIds: $studentIds) as $ids) {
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
