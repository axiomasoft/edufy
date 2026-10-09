<?php

declare(strict_types=1);

namespace Identity\Application\Bootstrap;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Contracts\SchoolCreationAuthorizer;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\AdminPermission;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class AuthorizeSchoolCreation implements SchoolCreationAuthorizer
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private AuthorizationEngine|Closure|null $authorization = null,
    ) {}

    public function assertAllowed(string $actorId, string $countryId): void
    {
        ServiceCatalog::requireCapability('identity.school_creation');

        if (! $this->tenant()->isPlatform()) {
            throw new AuthorizationException('School creation requires the explicit platform and country context.');
        }
        $context = $this->authorization()->currentContext(panelId: 'admin');
        if (($context['type'] ?? null) !== 'country' || ($context['id'] ?? null) !== $countryId) {
            throw new AuthorizationException('School creation requires the explicit platform and country context.');
        }

        $user = User::query()->find($actorId);
        if ($user === null || ! $user->is_platform_admin) {
            throw new AuthorizationException('The actor cannot create a school.');
        }

        if (! $this->authorization()->grants(user: $user, panelId: 'admin', permission: 'admin.'.AdminPermission::SchoolCreate->value)) {
            throw new AuthorizationException('The actor cannot create a school.');
        }
    }

    private function tenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function authorization(): AuthorizationEngine
    {
        $dependency = $this->authorization;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuthorizationEngine::class));
    }
}
