<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use LogicException;
use SchoolOrg\Application\Ports\Identity\SchoolPermissionReader;

final readonly class MembershipPermissionReader implements SchoolPermissionReader
{
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private MembershipRoleSource|Closure|null $roles = null,
    ) {}

    public function roleFor(string $actorId, string $permission): ?string
    {
        if (! $this->hasSchoolContext() || ! str_starts_with($permission, 'app.')) {
            return null;
        }
        foreach ($this->resolveRoles()->roles($actorId) as $roleClass) {
            $role = new $roleClass;
            if (in_array($permission, $role->permissions(), true)) {
                return $this->roleName($roleClass);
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
            $this->resolveRoles()->activeStaffUserIds(),
            fn (string $actorId): bool => $this->roleForMembership($actorId, $permission) !== null,
        ));
    }

    private function roleForMembership(string $actorId, string $permission): ?string
    {
        foreach ($this->resolveRoles()->roles($actorId) as $roleClass) {
            $role = new $roleClass;
            if (in_array($permission, $role->permissions(), true)) {
                return $this->roleName($roleClass);
            }
        }

        return null;
    }

    private function hasSchoolContext(): bool
    {
        try {
            return $this->resolveTenant()->key()->storedId() !== null;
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

    private function roleName(string $roleClass): string
    {
        return match ($roleClass) {
            SchoolAdminRole::class => 'school-admin',
            DirectorRole::class => 'director',
            MethodistRole::class => 'methodist',
            SecretaryRole::class => 'secretary',
            TeacherRole::class => 'teacher',
            HomeroomTeacherRole::class => 'homeroom-teacher',
            StudentRole::class => 'student',
            ParentRole::class => 'parent',
            default => 'unknown',
        };
    }
}
