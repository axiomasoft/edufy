<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use LogicException;
use SchoolOrg\Application\Ports\Identity\AccountGrants;
use SchoolOrg\Application\Ports\Identity\SchoolPermissionReader;

final readonly class MembershipPermissionReader implements SchoolPermissionReader
{
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private MembershipRoleSource|Closure|null $roles = null,
        private AccountGrants|Closure|null $permissions = null,
    ) {}

    public function roleFor(string $actorId, string $permission): ?string
    {
        ServiceCatalog::requireCapability('school.identity_account_validation');

        if (! $this->hasSchoolContext() || ! str_starts_with($permission, 'app.')) {
            return null;
        }
        $roles = $this->resolveRoles()->roles($actorId);
        if ($roles === [] || ! $this->resolvePermissions()->grants(userId: $actorId, panelId: 'app', permission: $permission)) {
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
        ServiceCatalog::requireCapability('school.identity_account_validation');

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

    private function resolvePermissions(): AccountGrants
    {
        $dependency = $this->permissions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AccountGrants::class));
    }
}
