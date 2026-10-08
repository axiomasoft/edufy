<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionLayer;
use AzGuard\Registry\Values\PermissionSet;
use BackedEnum;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Platform\Contracts\TenantContext;

final readonly class MembershipPermissionLayer implements PermissionLayer
{
    public function __construct(private MembershipRoleSource $roles, private SchoolMembershipReader $memberships, private TenantContext $tenant, private AuthorizationContextManager $contexts) {}

    public function apply(PermissionSet $global, Authenticatable $user, string $panelId): PermissionSet
    {
        $authId = $user->getAuthIdentifier();
        $userId = is_scalar($authId) ? (string) $authId : '';
        if (User::query()->whereKey($userId)->whereNotNull('merged_into_id')->exists()) {
            return PermissionSet::empty();
        }
        if ($panelId === 'admin') {
            return $this->tenant->isPlatform() && $this->memberships->schoolIds($userId) === [] && $user instanceof User && $user->is_platform_admin
                ? PermissionSet::fromKeys($this->permissionKeys(new PlatformAdminRole)) : PermissionSet::empty();
        }
        if ($panelId === 'gov') {
            return $global;
        }
        $context = $this->contexts->current($panelId);
        if ($panelId !== 'app' || $context === null || $this->tenant->isPlatform()) {
            return PermissionSet::empty();
        }
        $school = $this->tenant->schoolId();
        if ($context->contextType === 'school' && $context->contextId !== $school) {
            return PermissionSet::empty();
        }
        if (! in_array($context->contextType, ['school', 'class'], true)) {
            return PermissionSet::empty();
        }
        $set = PermissionSet::empty();
        foreach ($this->roles->roles(userId: $userId, classId: $context->contextType === 'class' ? (string) $context->contextId : null) as $role) {
            $set = $set->merge(PermissionSet::fromKeys($this->permissionKeys(new $role)));
        }

        return $set;
    }

    public function cacheDiscriminator(string $panelId): string
    {
        $context = $this->contexts->current($panelId);
        if ($panelId === 'admin') {
            return $this->tenant->isPlatform() ? 'explicit-platform' : 'no-platform';
        }
        if ($panelId === 'gov') {
            $govContext = $this->contexts->current(panelId: 'gov');

            return $govContext === null
                ? 'no-context'
                : 'gov:'.$govContext->contextType.':'.$govContext->contextId;
        }
        if ($context === null) {
            return 'no-context';
        }

        return ($this->tenant->schoolId() ?? 'platform').':'.$context->contextType.':'.$context->contextId;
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
}
