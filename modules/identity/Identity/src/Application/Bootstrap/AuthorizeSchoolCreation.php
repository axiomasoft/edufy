<?php

declare(strict_types=1);

namespace Identity\Application\Bootstrap;

use App\Runtime\CompositionManifest;
use Closure;
use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionResolverInterface;
use Identity\Contracts\SchoolCreationAuthorizer;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\AdminPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class AuthorizeSchoolCreation implements SchoolCreationAuthorizer
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private AuthorizationContextManager|Closure|null $contexts = null,
        private PermissionResolverInterface|Closure|null $permissions = null,
    ) {}

    public function assertAllowed(string $actorId, string $countryId): void
    {
        app(CompositionManifest::class)->requireCapability('identity.school_creation');

        $context = $this->contexts()->current(panelId: 'admin');
        if (! $this->tenant()->isPlatform() || $context?->contextType !== 'country'
            || $context->contextId !== $countryId) {
            throw new AuthorizationException('School creation requires the explicit platform and country context.');
        }

        $user = User::query()->find($actorId);
        if ($user === null || ! $user->is_platform_admin) {
            throw new AuthorizationException('The actor cannot create a school.');
        }

        $this->permissions()->forgetRequestCache(user: $user, panelId: 'admin');
        if (! $this->permissions()->forUser(user: $user, panelId: 'admin')
            ->grants('admin.'.AdminPermission::SchoolCreate->value)) {
            throw new AuthorizationException('The actor cannot create a school.');
        }
    }
    private function tenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function contexts(): AuthorizationContextManager
    {
        $dependency = $this->contexts;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuthorizationContextManager::class));
    }

    private function permissions(): PermissionResolverInterface
    {
        $dependency = $this->permissions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(PermissionResolverInterface::class));
    }
}
