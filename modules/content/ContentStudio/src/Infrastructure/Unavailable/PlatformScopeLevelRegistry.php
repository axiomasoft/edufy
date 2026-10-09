<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Platform\ScopeLevelRegistry;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: platform capability is not available in the content service until pending:B4.1; every call throws before any SQL/IO. */
final class PlatformScopeLevelRegistry implements ScopeLevelRegistry
{
    public function activeLevelsFor(string $resolver): array
    {
        throw new CapabilityUnavailable('content.platform.scope_level_registry.activeLevelsFor', 'platform', 'pending:B4.1');
    }
}
