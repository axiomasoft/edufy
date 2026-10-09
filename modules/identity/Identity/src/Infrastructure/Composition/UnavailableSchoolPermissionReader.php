<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Composition;

use Edufy\Runtime\CapabilityUnavailable;
use Identity\Contracts\SchoolPermissionReader;

/** Admission for the school-owned protocol; B2/C1 implementation is pending. */
final readonly class UnavailableSchoolPermissionReader implements SchoolPermissionReader
{
    public function roleFor(string $actorId, string $permission): ?string
    {
        throw new CapabilityUnavailable('identity.school_permissions', 'school', 'B2_C1_permission_protocol_pending');
    }

    public function actorIdsFor(string $permission): array
    {
        throw new CapabilityUnavailable('identity.school_permissions', 'school', 'B2_C1_permission_protocol_pending');
    }
}
