<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ParentRelationshipReader (owner: identity); owning identity protocol unavailable. */
interface ParentRelationshipReader
{
    /**
     * @param  list<string>  $studentIds
     * @return array<string, list<string>> student ID => parent IDs
     */
    public function parentsForStudents(array $studentIds): array;
}
