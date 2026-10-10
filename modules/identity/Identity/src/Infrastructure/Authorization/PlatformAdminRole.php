<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Roles\Attributes\Role;
use AzGuard\Roles\BaseRole;

#[Role(key: 'platform-admin', label: 'Platform admin')]
final class PlatformAdminRole extends BaseRole
{
    public function permissions(): array
    {
        return [AdminPermission::AccountMerge->value, AdminPermission::SchoolCreate->value];
    }
}
