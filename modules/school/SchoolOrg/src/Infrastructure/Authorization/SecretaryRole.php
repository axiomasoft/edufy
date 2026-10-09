<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use AzGuard\Roles\BaseRole;

final class SecretaryRole extends BaseRole
{
    public function permissions(): array
    {
        return ['app.contingent.transfer.manage', 'app.contingent.transfer.notify'];
    }
}
