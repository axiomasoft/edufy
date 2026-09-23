<?php

declare(strict_types=1);

namespace Government\Authorization;

use AzGuard\Roles\BaseRole;
use Override;

final class MinistryOfficialRole extends BaseRole
{
    #[Override]
    public function permissions(): array
    {
        return GovPermissionCatalog::permissions();
    }
}
