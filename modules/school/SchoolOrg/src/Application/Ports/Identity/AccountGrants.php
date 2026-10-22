<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Identity;

/** Identity consumer port: account merge state of a user over identity.principal.resolve (replaces Identity User queries + AzGuard 0.5 PermissionResolverInterface) */
interface AccountGrants
{
    public function isMerged(string $userId): bool;
}
