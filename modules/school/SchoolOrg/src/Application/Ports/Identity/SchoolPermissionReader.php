<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Identity;

use SchoolOrg\Contracts\SchoolPermissionReader as OwnerSchoolPermissionReader;

/** Local consumer copy of Identity/Contracts/SchoolPermissionReader (owner: identity); compatible extension of the school owner contract. */
interface SchoolPermissionReader extends OwnerSchoolPermissionReader
{
    /** Actual granting role in the explicit school context, or null when access is denied. */
    public function roleFor(string $actorId, string $permission): ?string;

    /** @return list<string> Active staff recipients for a semantic permission in the explicit school context. */
    public function actorIdsFor(string $permission): array;
}
