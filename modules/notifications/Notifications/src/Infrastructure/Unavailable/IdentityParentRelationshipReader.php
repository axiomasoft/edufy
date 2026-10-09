<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Identity\ParentRelationshipReader;

/** A2.4: identity capability is not available in the notifications service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityParentRelationshipReader implements ParentRelationshipReader
{
    public function childrenAmong(string $parentId, array $studentIds): array
    {
        throw new CapabilityUnavailable('notifications.identity.parent_relationship_reader.childrenAmong', 'identity', 'pending:B2.1');
    }

    public function parentsForStudents(array $studentIds): array
    {
        throw new CapabilityUnavailable('notifications.identity.parent_relationship_reader.parentsForStudents', 'identity', 'pending:B2.1');
    }

    public function studentIdsForParent(string $parentId): array
    {
        throw new CapabilityUnavailable('notifications.identity.parent_relationship_reader.studentIdsForParent', 'identity', 'pending:B2.1');
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        throw new CapabilityUnavailable('notifications.identity.parent_relationship_reader.linksParentToStudent', 'identity', 'pending:B2.1');
    }
}
