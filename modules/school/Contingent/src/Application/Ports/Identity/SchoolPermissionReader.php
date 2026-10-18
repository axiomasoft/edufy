<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/SchoolPermissionReader (owner: identity); owning Identity protocol pending. */
interface SchoolPermissionReader
{
    /** Actual granting role in the explicit school context, or null when access is denied. */
    public function roleFor(string $actorId, string $permission): ?string;

    /** @return list<string> Active staff recipients for a semantic permission in the explicit school context. */
    public function actorIdsFor(string $permission): array;
}
