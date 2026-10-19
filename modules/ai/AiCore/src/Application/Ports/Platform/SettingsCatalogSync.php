<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Platform;

/** Consumer port (owner: platform; integration pending): synchronize setting definitions into the platform settings catalog (replaces Platform Infrastructure/Settings/SettingsCatalog in migrations). */
interface SettingsCatalogSync
{
    public function synchronize(): void;
}
