<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Domain\Models\User;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AzGuardAuthorizationEngine implements AuthorizationEngine
{
    public function grants(User $user, string $panelId, string $permission): bool
    {
        throw new CapabilityUnavailable('identity.authorization.grants', 'identity', 'pending:identity.authorization.grants');
    }

    public function currentContext(string $panelId): ?array
    {
        throw new CapabilityUnavailable('identity.authorization.current_context', 'identity', 'pending:identity.authorization.current_context');
    }

    public function withinContext(User $user, string $panelId, string $type, string $id, callable $operation): mixed
    {
        throw new CapabilityUnavailable('identity.authorization.within_context', 'identity', 'pending:identity.authorization.within_context');
    }
}
