<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ParentRelationshipReader (owner: identity); owning Identity protocol pending. */
interface ParentRelationshipReader
{
    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function childrenAmong(string $parentId, array $studentIds): array;

    public function linksParentToStudent(string $parentId, string $studentId): bool;
}
