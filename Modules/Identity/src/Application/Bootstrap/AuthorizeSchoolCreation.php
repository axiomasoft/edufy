<?php

declare(strict_types=1);

namespace Identity\Application\Bootstrap;

use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionResolverInterface;
use Identity\Contracts\SchoolCreationAuthorizer;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\AdminPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Platform\Contracts\TenantContext;

final readonly class AuthorizeSchoolCreation implements SchoolCreationAuthorizer
{
    public function __construct(
        private TenantContext $tenant,
        private AuthorizationContextManager $contexts,
        private PermissionResolverInterface $permissions,
    ) {}

    public function assertAllowed(string $actorId, string $countryId): void
    {
        $context = $this->contexts->current(panelId: 'admin');
        if (! $this->tenant->isPlatform() || $context?->contextType !== 'country'
            || $context->contextId !== $countryId) {
            throw new AuthorizationException('School creation requires the explicit platform and country context.');
        }

        $user = User::query()->find($actorId);
        if ($user === null || ! $user->is_platform_admin) {
            throw new AuthorizationException('The actor cannot create a school.');
        }

        $this->permissions->forgetRequestCache(user: $user, panelId: 'admin');
        if (! $this->permissions->forUser(user: $user, panelId: 'admin')
            ->grants('admin.'.AdminPermission::SchoolCreate->value)) {
            throw new AuthorizationException('The actor cannot create a school.');
        }
    }
}
