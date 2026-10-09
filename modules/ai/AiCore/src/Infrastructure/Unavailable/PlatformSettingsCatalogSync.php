<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\SettingsCatalogSync;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: platform capability is not available in the ai service until pending:B4.1; every call throws before any SQL/IO. */
final class PlatformSettingsCatalogSync implements SettingsCatalogSync
{
    public function synchronize(): void
    {
        throw new CapabilityUnavailable('ai.platform.settings_catalog_sync.synchronize', 'platform', 'pending:B4.1');
    }
}
