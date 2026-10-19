<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Platform\ModuleCatalog;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformModuleCatalog implements ModuleCatalog
{
    public function modules(): array
    {
        throw new CapabilityUnavailable('notifications.platform.module_catalog.modules', 'platform', 'pending:notifications.platform.module_catalog.modules');
    }
}
