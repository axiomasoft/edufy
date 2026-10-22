<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ParentRelationshipReader (owner: identity); owning Identity protocol pending. */
interface ParentRelationshipReader
{
    /**
     * @param  list<string>  $studentIds
     * @return array<string, list<string>> student ID => parent IDs
     */
    public function parentsForStudents(array $studentIds): array;
}
