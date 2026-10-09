<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use Closure;

use App\Runtime\CompositionManifest;
use AzGuard\Contracts\PermissionResolverInterface;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Domain\Models\User;
use LogicException;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MembershipPermissionReader implements SchoolPermissionReader
{
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private MembershipRoleSource|Closure|null $roles = null,
        private PermissionResolverInterface|Closure|null $permissions = null,
    ) {}

    public function roleFor(string $actorId, string $permission): ?string
    {
        app(CompositionManifest::class)->requireCapability('school.identity_account_validation');

        if (! $this->hasSchoolContext() || ! str_starts_with($permission, 'app.')) {
            return null;
        }
        $user = User::query()->find($actorId);
        $roles = $this->resolveRoles()->roles($actorId);
        if ($user === null || $roles === [] || ! $this->resolvePermissions()->forUser(user: $user, panelId: 'app')->grants($permission)) {
            return null;
        }
        foreach ($roles as $roleClass) {
            $role = new $roleClass;
            if (in_array($permission, $role->permissions(), true)) {
                return $role->getName();
            }
        }

        return null;
    }

    public function actorIdsFor(string $permission): array
    {
        app(CompositionManifest::class)->requireCapability('school.identity_account_validation');

        if (! $this->hasSchoolContext() || ! str_starts_with($permission, 'app.')) {
            return [];
        }

        return array_values(array_filter(
            $this->resolveRoles()->activeStaffUserIds(),
            fn (string $actorId): bool => $this->roleForMembership($actorId, $permission) !== null,
        ));
    }

    private function roleForMembership(string $actorId, string $permission): ?string
    {
        foreach ($this->resolveRoles()->roles($actorId) as $roleClass) {
            $role = new $roleClass;
            if (in_array($permission, $role->permissions(), true)) {
                return $role->getName();
            }
        }

        return null;
    }

    private function hasSchoolContext(): bool
    {
        try {
            return $this->resolveTenant()->schoolId() !== null;
        } catch (LogicException) {
            return false;
        }
    }
    private function resolveTenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }
    private function resolveRoles(): MembershipRoleSource
    {
        $dependency = $this->roles;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(MembershipRoleSource::class));
    }
    private function resolvePermissions(): PermissionResolverInterface
    {
        $dependency = $this->permissions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(PermissionResolverInterface::class));
    }
}
