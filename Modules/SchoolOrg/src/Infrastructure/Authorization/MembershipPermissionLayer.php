<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use Closure;

use App\Runtime\CompositionManifest;
use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionLayer;
use AzGuard\Registry\Values\PermissionSet;
use BackedEnum;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MembershipPermissionLayer implements PermissionLayer
{
    public function __construct(
        private MembershipRoleSource|Closure|null $roles = null,
        private SchoolMembershipReader|Closure|null $memberships = null,
        private TenantContext|Closure|null $tenant = null,
        private AuthorizationContextManager|Closure|null $contexts = null,
    ) {}

    public function apply(PermissionSet $global, Authenticatable $user, string $panelId): PermissionSet
    {
        app(CompositionManifest::class)->requireCapability('school.identity_account_validation');

        $authId = $user->getAuthIdentifier();
        $userId = is_scalar($authId) ? (string) $authId : '';
        if (User::query()->whereKey($userId)->whereNotNull('merged_into_id')->exists()) {
            return PermissionSet::empty();
        }
        $context = $this->resolveContexts()->current($panelId);
        if ($panelId !== 'app' || $context === null || $this->resolveTenant()->isPlatform()) {
            return PermissionSet::empty();
        }
        $school = $this->resolveTenant()->schoolId();
        if ($context->contextType === 'school' && $context->contextId !== $school) {
            return PermissionSet::empty();
        }
        if (! in_array($context->contextType, ['school', 'class'], true)) {
            return PermissionSet::empty();
        }
        $set = PermissionSet::empty();
        foreach ($this->resolveRoles()->roles(userId: $userId, classId: $context->contextType === 'class' ? (string) $context->contextId : null) as $role) {
            $set = $set->merge(PermissionSet::fromKeys($this->permissionKeys(new $role)));
        }

        return $set;
    }

    public function cacheDiscriminator(string $panelId): string
    {
        app(CompositionManifest::class)->requireCapability('school.identity_account_validation');

        $context = $this->resolveContexts()->current($panelId);
        if ($context === null) {
            return 'no-context';
        }

        return ($this->resolveTenant()->schoolId() ?? 'platform').':'.$context->contextType.':'.$context->contextId;
    }

    /** @return list<string> */
    private function permissionKeys(object $role): array
    {
        if (! method_exists($role, 'permissions')) {
            return [];
        }
        $permissions = $role->permissions();
        if (! is_iterable($permissions)) {
            return [];
        }
        $keys = [];
        foreach ($permissions as $permission) {
            if ($permission instanceof BackedEnum) {
                $keys[] = (string) $permission->value;

                continue;
            }
            if (! is_scalar($permission)) {
                continue;
            }
            $keys[] = (string) $permission;
        }

        return $keys;
    }
    private function resolveRoles(): MembershipRoleSource
    {
        $dependency = $this->roles;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(MembershipRoleSource::class));
    }
    private function resolveMemberships(): SchoolMembershipReader
    {
        $dependency = $this->memberships;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(SchoolMembershipReader::class));
    }
    private function resolveTenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }
    private function resolveContexts(): AuthorizationContextManager
    {
        $dependency = $this->contexts;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuthorizationContextManager::class));
    }
}
