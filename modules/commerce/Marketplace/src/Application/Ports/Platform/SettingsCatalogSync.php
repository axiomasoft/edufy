<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Platform;

/** Consumer port (platform capability, integration pending): seed platform scope levels and synchronize setting definitions (replaces Platform SetScopeLevel/SetScopeLevelsSeeder/SettingsCatalog in migrations) */
interface SettingsCatalogSync
{
    public function synchronize(): void;
}
