<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Identity;

/** Identity consumer port (owning protocol pending): account merge state and panel permission grants of a user (replaces Identity User queries + AzGuard 0.5 PermissionResolverInterface) */
interface AccountGrants
{
    public function isMerged(string $userId): bool;

    public function grants(string $userId, string $panelId, string $permission): bool;
}
