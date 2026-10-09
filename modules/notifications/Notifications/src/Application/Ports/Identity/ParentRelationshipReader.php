<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ParentRelationshipReader (owner: identity); disposition pending:B2.1 (A2.4). */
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
