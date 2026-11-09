<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Identity;

use Marketplace\Application\Ports\Identity\ParentRelationshipReader;

/** Parent link check over identity.guardianship.read (ids only). */
final readonly class HttpParentRelationshipReader implements ParentRelationshipReader
{
    public function __construct(private IdentityPrincipals $identity) {}

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        $links = $this->identity->call('identity.guardianship.read', ['parent_id' => $parentId, 'student_ids' => [$studentId]], 'parent_relationship_reader.links_parent_to_student')['links'] ?? [];

        return in_array(['parent_id' => $parentId, 'student_id' => $studentId], is_array($links) ? $links : [], true);
    }
}
