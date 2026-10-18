<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Application\Ports\Identity\SchoolPermissionReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: identity capability is not available in the school service until pending:B2.1; every call throws before any SQL/IO. */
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
