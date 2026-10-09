<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Domain\Models\User;

/** A2.4: fail-closed until B2.1 ports Identity authorization to the pinned AzGuard 0.6 API; throws before any SQL/IO. */
final class AzGuardAuthorizationEngine implements AuthorizationEngine
{
    public function grants(User $user, string $panelId, string $permission): bool
    {
        throw new CapabilityUnavailable('identity.authorization.grants', 'identity', 'pending:B2.1');
    }

    public function currentContext(string $panelId): ?array
    {
        throw new CapabilityUnavailable('identity.authorization.current_context', 'identity', 'pending:B2.1');
    }

    public function withinContext(User $user, string $panelId, string $type, string $id, callable $operation): mixed
    {
        throw new CapabilityUnavailable('identity.authorization.within_context', 'identity', 'pending:B2.1');
    }
}
