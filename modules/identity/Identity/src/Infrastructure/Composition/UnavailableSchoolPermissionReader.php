<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Composition;

use Edufy\Runtime\CapabilityUnavailable;
use Identity\Contracts\SchoolPermissionReader;

/** An unconfigured School connection supplies no permission facts. */
final readonly class UnavailableSchoolPermissionReader implements SchoolPermissionReader
{
    public function roleFor(string $actorId, string $permission): ?string
    {
        throw new CapabilityUnavailable('identity.school_permissions', 'school', 'school_wire_not_configured');
    }

    public function actorIdsFor(string $permission): array
    {
        throw new CapabilityUnavailable('identity.school_permissions', 'school', 'school_wire_not_configured');
    }
}
