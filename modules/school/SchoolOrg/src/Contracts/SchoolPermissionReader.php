<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Public school-owned permission facts (owner: school); resolves to the guarded school composition. */
interface SchoolPermissionReader
{
    /** Actual granting role in the explicit school context, or null when access is denied. */
    public function roleFor(string $actorId, string $permission): ?string;

    /** @return list<string> Active staff recipients for a semantic permission in the explicit school context. */
    public function actorIdsFor(string $permission): array;
}
