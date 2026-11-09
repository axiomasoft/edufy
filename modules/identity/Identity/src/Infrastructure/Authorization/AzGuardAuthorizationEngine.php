<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\AzGuardManager;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Panels\CurrentPanel;
use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Domain\Models\User;
use Throwable;

/**
 * Calls AzGuard 0.6. A thrown check is recorded and denied — never turned into an allow.
 * Only the admin panel is answered. School, ministry and club object rights are not granted here.
 */
final class AzGuardAuthorizationEngine implements AuthorizationEngine
{
    public ?string $lastException = null;

    public function __construct(private readonly AzGuardManager $guard, private readonly CurrentPanel $currentPanel) {}

    public function grants(User $user, string $panelId, string $permission): bool
    {
        if ($panelId !== 'admin') {
            return false;
        }
        try {
            return $this->guard->check($user, $permission, guard: $panelId);
        } catch (Throwable $e) {
            $this->lastException = $e::class.': '.$e->getMessage();

            return false;
        }
    }

    public function currentContext(string $panelId): ?array
    {
        if ($panelId !== 'admin') {
            return null;
        }
        $scope = $this->guard->currentScope();
        if ($scope === null || $scope->type() === null || $scope->id() === null) {
            return null;
        }

        return ['type' => $scope->type(), 'id' => $scope->id()];
    }

    public function withinContext(User $user, string $panelId, string $type, string $id, callable $operation): mixed
    {
        if ($panelId !== 'admin') {
            return $operation();
        }
        $panel = $this->guard->panels()[$panelId] ?? null;
        $previous = $this->currentPanel->get();
        if ($panel !== null) {
            $this->currentPanel->set($panel);
        }
        try {
            return $this->guard->withinScope(AssignmentScopeRef::of($type, $id), $operation);
        } catch (Throwable $e) {
            $this->lastException = $e::class.': '.$e->getMessage();

            throw $e;
        } finally {
            $this->currentPanel->set($previous);
        }
    }
}
