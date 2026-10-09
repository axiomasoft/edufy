<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Platform\SettingsCatalogSync;

/** A2.4: platform capability is not available in the commerce service until pending:B4.1; every call throws before any SQL/IO. */
final class PlatformSettingsCatalogSync implements SettingsCatalogSync
{
    public function synchronize(): void
    {
        throw new CapabilityUnavailable('commerce.platform.settings_catalog_sync.synchronize', 'platform', 'pending:B4.1');
    }
}
