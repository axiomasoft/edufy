<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: identity capability is not available in the academy service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityParentRelationshipReader implements ParentRelationshipReader
{
    public function childrenAmong(string $parentId, array $studentIds): array
    {
        throw new CapabilityUnavailable('academy.identity.parent_relationship_reader.childrenAmong', 'identity', 'pending:B2.1');
    }

    public function parentsForStudents(array $studentIds): array
    {
        throw new CapabilityUnavailable('academy.identity.parent_relationship_reader.parentsForStudents', 'identity', 'pending:B2.1');
    }

    public function studentIdsForParent(string $parentId): array
    {
        throw new CapabilityUnavailable('academy.identity.parent_relationship_reader.studentIdsForParent', 'identity', 'pending:B2.1');
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        throw new CapabilityUnavailable('academy.identity.parent_relationship_reader.linksParentToStudent', 'identity', 'pending:B2.1');
    }
}
