<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\School;

use SchoolOrg\Contracts\SchoolPermissionReader as OwnerSchoolPermissionReader;

/** Local consumer of SchoolOrg/Contracts/SchoolPermissionReader inside cell school. */
interface SchoolPermissionReader extends OwnerSchoolPermissionReader
{
    /** Actual granting role in the explicit school context, or null when access is denied. */
    public function roleFor(string $actorId, string $permission): ?string;

    /** @return list<string> Active staff recipients for a semantic permission in the explicit school context. */
    public function actorIdsFor(string $permission): array;
}
