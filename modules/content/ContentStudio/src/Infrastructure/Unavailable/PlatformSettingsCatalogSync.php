<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Platform\SettingsCatalogSync;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: platform capability is not available in the content service until pending:B4.1; every call throws before any SQL/IO. */
final class PlatformSettingsCatalogSync implements SettingsCatalogSync
{
    public function synchronize(): void
    {
        throw new CapabilityUnavailable('content.platform.settings_catalog_sync.synchronize', 'platform', 'pending:B4.1');
    }
}
