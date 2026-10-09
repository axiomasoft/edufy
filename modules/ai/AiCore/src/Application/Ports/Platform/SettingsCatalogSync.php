<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Platform;

/** A2.4 consumer port (platform capability, pending:B4.1): synchronize setting definitions into the platform settings catalog (replaces Platform Infrastructure/Settings/SettingsCatalog in migrations) */
interface SettingsCatalogSync
{
    public function synchronize(): void;
}
