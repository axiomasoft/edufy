<?php

declare(strict_types=1);

namespace Edufy\Sdk\Access;

interface PermissionCatalogContributor
{
    /** @return list<PermissionDefinition> */
    public function permissions(): array;

    /** @return list<RolePresetGrant> */
    public function presets(): array;
}
