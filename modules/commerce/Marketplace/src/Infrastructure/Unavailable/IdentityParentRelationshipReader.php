<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\ParentRelationshipReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityParentRelationshipReader implements ParentRelationshipReader
{
    public function childrenAmong(string $parentId, array $studentIds): array
    {
        throw new CapabilityUnavailable('commerce.identity.parent_relationship_reader.childrenAmong', 'identity', 'pending:commerce.identity.parent_relationship_reader.childrenAmong');
    }

    public function parentsForStudents(array $studentIds): array
    {
        throw new CapabilityUnavailable('commerce.identity.parent_relationship_reader.parentsForStudents', 'identity', 'pending:commerce.identity.parent_relationship_reader.parentsForStudents');
    }

    public function studentIdsForParent(string $parentId): array
    {
        throw new CapabilityUnavailable('commerce.identity.parent_relationship_reader.studentIdsForParent', 'identity', 'pending:commerce.identity.parent_relationship_reader.studentIdsForParent');
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        throw new CapabilityUnavailable('commerce.identity.parent_relationship_reader.linksParentToStudent', 'identity', 'pending:commerce.identity.parent_relationship_reader.linksParentToStudent');
    }
}
