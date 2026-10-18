<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** Platform consumer port: synchronise the platform settings catalog from config/settings.php through the owning protocol instead of using Platform SettingsCatalog / SetScopeLevelsSeeder in content migrations. */
interface SettingsCatalogSync
{
    public function synchronize(): void;
}
