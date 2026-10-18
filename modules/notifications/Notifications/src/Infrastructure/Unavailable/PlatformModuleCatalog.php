<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Platform\ModuleCatalog;

/** A2.4: platform capability is not available in the notifications service until pending:B4.1; every call throws before any SQL/IO. */
final class PlatformModuleCatalog implements ModuleCatalog
{
    public function modules(): array
    {
        throw new CapabilityUnavailable('notifications.platform.module_catalog.modules', 'platform', 'pending:notifications.platform.module_catalog.modules');
    }
}
