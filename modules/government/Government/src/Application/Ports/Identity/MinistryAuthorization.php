<?php

declare(strict_types=1);

namespace Government\Application\Ports\Identity;

/** Identity consumer port with fail-closed ministry authorization: panel grants, platform-admin flag and explicit ministry authorization context of a user (replaces Identity User + AzGuard 0.5 PermissionResolverInterface/AuthorizationContextManager; AzGuard 0.6 has no such API) */
interface MinistryAuthorization
{
    public function grants(string $userId, string $panelId, string $permission): bool;

    public function isPlatformAdmin(string $userId): bool;

    public function withinContext(string $userId, string $panelId, string $type, string $id, callable $operation): mixed;
}
