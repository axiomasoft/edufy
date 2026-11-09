<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ParentRelationshipReader (owner: identity); owning protocol not configured. */
interface ParentRelationshipReader
{
    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function childrenAmong(string $parentId, array $studentIds): array;
}
