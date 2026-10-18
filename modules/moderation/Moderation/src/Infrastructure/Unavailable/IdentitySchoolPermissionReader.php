<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Identity\SchoolPermissionReader;

/** A2.4: identity capability is not available in the moderation service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentitySchoolPermissionReader implements SchoolPermissionReader
{
    public function roleFor(string $actorId, string $permission): ?string
    {
        throw new CapabilityUnavailable('moderation.identity.school_permission_reader.roleFor', 'identity', 'pending:moderation.identity.school_permission_reader.roleFor');
    }

    public function actorIdsFor(string $permission): array
    {
        throw new CapabilityUnavailable('moderation.identity.school_permission_reader.actorIdsFor', 'identity', 'pending:moderation.identity.school_permission_reader.actorIdsFor');
    }
}
