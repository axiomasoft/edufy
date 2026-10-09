<?php

declare(strict_types=1);

namespace Identity\Application\Ports\Authorization;

use Identity\Domain\Models\User;

/**
 * Identity-owned seam over the authorization engine (AzGuard).
 *
 * A2.4: the pinned AzGuard HEAD (0.6 rewrite) removed the 0.5 API that Identity used
 * (PermissionResolverInterface, PermissionLayer, Context\AuthorizationContextManager, HasPermissions).
 * Until B2.1 ports Identity to the 0.6 panels/sources model, the bound adapter fails closed.
 */
interface AuthorizationEngine
{
    /** Fresh (request-cache bypassing) check of a qualified permission key, e.g. "admin.school.create". */
    public function grants(User $user, string $panelId, string $permission): bool;

    /** @return array{type: string, id: string}|null the explicit authorization context of the panel */
    public function currentContext(string $panelId): ?array;

    /**
     * Runs the operation with the explicit authorization context set for the panel and restores the previous one.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    public function withinContext(User $user, string $panelId, string $type, string $id, callable $operation): mixed;
}
