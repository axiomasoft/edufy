<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Platform;

/** A2.4 consumer port (platform capability, pending:B4.1): seed platform scope levels and synchronize setting definitions (replaces Platform SetScopeLevel/SetScopeLevelsSeeder/SettingsCatalog in migrations) */
interface SettingsCatalogSync
{
    public function synchronize(): void;
}
