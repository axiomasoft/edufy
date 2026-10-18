<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\Identity\ParentRelationshipReader;

/** A2.5: identity capability is not available in the public service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityParentRelationshipReader implements ParentRelationshipReader
{
    public function childrenAmong(string $parentId, array $studentIds): array
    {
        throw new CapabilityUnavailable('public.identity.parent_relationship_reader.childrenAmong', 'identity', 'pending:public.identity.parent_relationship_reader.childrenAmong');
    }

    public function parentsForStudents(array $studentIds): array
    {
        throw new CapabilityUnavailable('public.identity.parent_relationship_reader.parentsForStudents', 'identity', 'pending:public.identity.parent_relationship_reader.parentsForStudents');
    }

    public function studentIdsForParent(string $parentId): array
    {
        throw new CapabilityUnavailable('public.identity.parent_relationship_reader.studentIdsForParent', 'identity', 'pending:public.identity.parent_relationship_reader.studentIdsForParent');
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        throw new CapabilityUnavailable('public.identity.parent_relationship_reader.linksParentToStudent', 'identity', 'pending:public.identity.parent_relationship_reader.linksParentToStudent');
    }
}
