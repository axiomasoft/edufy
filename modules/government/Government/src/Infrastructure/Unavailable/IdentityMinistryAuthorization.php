<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Identity\MinistryAuthorization;

/** A2.5: identity capability is not available in the government service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityMinistryAuthorization implements MinistryAuthorization
{
    public function grants(string $userId, string $panelId, string $permission): bool
    {
        throw new CapabilityUnavailable('government.identity.ministry_authorization.grants', 'identity', 'pending:government.identity.ministry_authorization.grants');
    }

    public function isPlatformAdmin(string $userId): bool
    {
        throw new CapabilityUnavailable('government.identity.ministry_authorization.isPlatformAdmin', 'identity', 'pending:government.identity.ministry_authorization.isPlatformAdmin');
    }

    public function withinContext(string $userId, string $panelId, string $type, string $id, callable $operation): mixed
    {
        throw new CapabilityUnavailable('government.identity.ministry_authorization.withinContext', 'identity', 'pending:government.identity.ministry_authorization.withinContext');
    }
}
