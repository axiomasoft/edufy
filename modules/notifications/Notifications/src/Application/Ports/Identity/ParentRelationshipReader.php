<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ParentRelationshipReader (owner: identity); availability follows the configured owner protocol. */
interface ParentRelationshipReader
{
    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function childrenAmong(string $parentId, array $studentIds): array;

    /**
     * @param  list<string>  $studentIds
     * @return array<string, list<string>> student ID => parent IDs
     */
    public function parentsForStudents(array $studentIds): array;

    /** @return list<string> */
    public function studentIdsForParent(string $parentId): array;

    public function linksParentToStudent(string $parentId, string $studentId): bool;
}
