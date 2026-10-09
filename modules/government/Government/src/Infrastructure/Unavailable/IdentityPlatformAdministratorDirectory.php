<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;

/** A2.5: identity capability is not available in the government service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityPlatformAdministratorDirectory implements PlatformAdministratorDirectory
{
    public function administratorIds(): array
    {
        throw new CapabilityUnavailable('government.identity.platform_administrator_directory.administratorIds', 'identity', 'pending:B2.1');
    }
}
