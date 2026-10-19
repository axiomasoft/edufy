<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Authorization;

use Contingent\Application\Ports\Identity\SchoolPermissionReader;
use SchoolOrg\Application\Ports\Identity\SchoolPermissionReader as SchoolOrgPermissions;

/** School permission is the staff role in school tables, not an Identity grant. */
final readonly class LocalSchoolPermissionReader implements SchoolPermissionReader
{
    public function __construct(private SchoolOrgPermissions $permissions) {}

    public function roleFor(string $actorId, string $permission): ?string
    {
        return $this->permissions->roleFor(actorId: $actorId, permission: $permission);
    }

    public function actorIdsFor(string $permission): array
    {
        return $this->permissions->actorIdsFor(permission: $permission);
    }
}
