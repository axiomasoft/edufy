<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Application\Ports\Identity\SchoolPermissionReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentitySchoolPermissionReader implements SchoolPermissionReader
{
    public function roleFor(string $actorId, string $permission): ?string
    {
        throw new CapabilityUnavailable('school.identity.school_permission_reader.roleFor', 'identity', 'pending:school.identity.school_permission_reader.roleFor');
    }

    public function actorIdsFor(string $permission): array
    {
        throw new CapabilityUnavailable('school.identity.school_permission_reader.actorIdsFor', 'identity', 'pending:school.identity.school_permission_reader.actorIdsFor');
    }
}
