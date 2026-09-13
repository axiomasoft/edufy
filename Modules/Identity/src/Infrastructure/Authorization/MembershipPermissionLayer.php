<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionLayer;
use AzGuard\Registry\Values\PermissionSet;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Contracts\Auth\Authenticatable;
use Platform\Contracts\TenantContext;

final readonly class MembershipPermissionLayer implements PermissionLayer
{
    public function __construct(private MembershipRoleSource $roles, private SchoolMembershipReader $memberships, private TenantContext $tenant, private AuthorizationContextManager $contexts) {}

    public function apply(PermissionSet $global, Authenticatable $user, string $panelId): PermissionSet
    {
        $userId = (string) $user->getAuthIdentifier();
        if ($panelId === 'admin') {
            return $this->tenant->isPlatform() && $this->memberships->schoolIds($userId) === [] && (bool) $user->is_platform_admin
                ? PermissionSet::fromKeys((new PlatformAdminRole)->permissions()) : PermissionSet::empty();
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
            $set = $set->merge(PermissionSet::fromKeys((new $role)->permissions()));
        }

        return $set;
    }

    public function cacheDiscriminator(string $panelId): string
    {
        $context = $this->contexts->current($panelId);
        if ($panelId === 'admin') {
            return $this->tenant->isPlatform() ? 'explicit-platform' : 'no-platform';
        }
        if ($context === null) {
            return 'no-context';
        }

        return ($this->tenant->schoolId() ?? 'platform').':'.$context->contextType.':'.$context->contextId;
    }
}
