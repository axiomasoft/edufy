<?php

declare(strict_types=1);

namespace App\Roles;

use AzGuard\Roles\BaseRole;

/**
 * Суперадмин платформы — полный доступ (wildcard).
 */
final class SuperAdminRole extends BaseRole
{
    public function getLevel(): int
    {
        return 1000;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return ['*'];
    }
}
