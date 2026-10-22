<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ParentRelationshipReader (owner: identity); owner protocol integration pending. */
interface ParentRelationshipReader
{
    public function linksParentToStudent(string $parentId, string $studentId): bool;
}
