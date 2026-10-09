<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** A2.5 consumer port (platform capability, pending:B4.1): synchronise the platform settings catalog from config/settings.php (replaces Platform SettingsCatalog / SetScopeLevelsSeeder in content migrations) */
interface SettingsCatalogSync
{
    public function synchronize(): void;
}
