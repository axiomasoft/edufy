<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Identity;

/** A2.5 consumer port (identity capability, pending:B2.1): account merge state and panel permission grants of a user (replaces Identity User queries + AzGuard 0.5 PermissionResolverInterface) */
interface AccountGrants
{
    public function isMerged(string $userId): bool;

    public function grants(string $userId, string $panelId, string $permission): bool;
}
