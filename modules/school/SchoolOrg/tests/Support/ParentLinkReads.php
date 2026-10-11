<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

/** C1.1: the four reads of the Identity parent_relationship_reader contract over the scripted ParentLinks store. */
trait ParentLinkReads
{
    public function __construct(private readonly ParentLinks $links) {}

    /** @param list<string> $studentIds @return list<string> */
    public function childrenAmong(string $parentId, array $studentIds): array
    {
        return array_values(array_intersect($studentIds, $this->studentIdsForParent($parentId)));
    }

    /** @param list<string> $studentIds @return array<string, list<string>> */
    public function parentsForStudents(array $studentIds): array
    {
        $out = [];
        foreach ($this->links->all() as $link) {
            if (in_array($link['student_id'], $studentIds, true)) {
                $out[$link['student_id']][] = $link['parent_id'];
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function studentIdsForParent(string $parentId): array
    {
        return array_values(array_unique(array_column(array_filter($this->links->all(), static fn (array $l): bool => $l['parent_id'] === $parentId), 'student_id')));
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        return in_array($studentId, $this->studentIdsForParent($parentId), true);
    }
}
