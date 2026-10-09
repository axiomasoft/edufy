<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Roles\BaseRole;

final class PlatformAdminRole extends BaseRole
{
    public function permissions(): array
    {
        return ['admin.'.AdminPermission::SchoolCreate->value, 'admin.'.AdminPermission::AccountMerge->value];
    }
}
