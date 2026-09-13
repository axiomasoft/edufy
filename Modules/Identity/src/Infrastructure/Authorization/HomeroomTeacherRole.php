<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Roles\BaseRole;

final class HomeroomTeacherRole extends BaseRole
{
    /** Каталог permissions добавляют доменные волны; wildcard запрещён. */
    public function permissions(): array
    {
        return [];
    }
}
