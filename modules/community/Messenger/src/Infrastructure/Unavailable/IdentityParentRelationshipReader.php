<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Identity\ParentRelationshipReader;

/** A2.5: identity capability is not available in the community service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityParentRelationshipReader implements ParentRelationshipReader
{
    public function childrenAmong(string $parentId, array $studentIds): array
    {
        throw new CapabilityUnavailable('community.identity.parent_relationship_reader.childrenAmong', 'identity', 'pending:community.identity.parent_relationship_reader.childrenAmong');
    }

    public function parentsForStudents(array $studentIds): array
    {
        throw new CapabilityUnavailable('community.identity.parent_relationship_reader.parentsForStudents', 'identity', 'pending:community.identity.parent_relationship_reader.parentsForStudents');
    }

    public function studentIdsForParent(string $parentId): array
    {
        throw new CapabilityUnavailable('community.identity.parent_relationship_reader.studentIdsForParent', 'identity', 'pending:community.identity.parent_relationship_reader.studentIdsForParent');
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        throw new CapabilityUnavailable('community.identity.parent_relationship_reader.linksParentToStudent', 'identity', 'pending:community.identity.parent_relationship_reader.linksParentToStudent');
    }
}
