<?php

declare(strict_types=1);

namespace Government\Domain\Authorization;

use AzGuard\Roles\Attributes\Role;
use AzGuard\Roles\BaseRole;
use Override;

#[Role(key: 'official', label: 'Ministry official')]
final class MinistryOfficialRole extends BaseRole
{
    #[Override]
    public function permissions(): array
    {
        return GovPermissionCatalog::permissions();
    }
}
