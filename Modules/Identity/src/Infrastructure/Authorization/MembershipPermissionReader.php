<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Contracts\PermissionResolverInterface;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Domain\Models\User;
use LogicException;
use Platform\Contracts\TenantContext;

final readonly class MembershipPermissionReader implements SchoolPermissionReader
{
    public function __construct(
        private TenantContext $tenant,
        private MembershipRoleSource $roles,
        private PermissionResolverInterface $permissions,
    ) {}

    public function roleFor(string $actorId, string $permission): ?string
    {
        if (! $this->hasSchoolContext() || ! str_starts_with($permission, 'app.')) {
            return null;
        }
        $user = User::query()->find($actorId);
        $roles = $this->roles->roles($actorId);
        if ($user === null || $roles === [] || ! $this->permissions->forUser(user: $user, panelId: 'app')->grants($permission)) {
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
        if (! $this->hasSchoolContext() || ! str_starts_with($permission, 'app.')) {
            return [];
        }

        return array_values(array_filter(
            $this->roles->activeStaffUserIds(),
            fn (string $actorId): bool => $this->roleForMembership($actorId, $permission) !== null,
        ));
    }

    private function roleForMembership(string $actorId, string $permission): ?string
    {
        foreach ($this->roles->roles($actorId) as $roleClass) {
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
            return $this->tenant->schoolId() !== null;
        } catch (LogicException) {
            return false;
        }
    }
}
