<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Contracts\PermissionLayer;
use AzGuard\Registry\Values\PermissionSet;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Edufy\Kernel\Tenancy\TenantContext;

/** Identity owns platform account rules; school grants stay with school. */
final readonly class IdentityPermissionLayer implements PermissionLayer
{
    public function __construct(private SchoolMembershipReader $memberships, private TenantContext $tenant) {}

    public function apply(PermissionSet $global, Authenticatable $user, string $panelId): PermissionSet
    {
        if ($panelId !== 'admin' || ! $this->tenant->isPlatform() || ! $user instanceof User || ! $user->is_platform_admin) {
            return PermissionSet::empty();
        }
        // Membership unavailability cannot be interpreted as an empty membership list.
        $schools = $this->memberships->schoolIds((string) $user->getAuthIdentifier());
        if ($schools !== [] || User::query()->whereKey((string) $user->getAuthIdentifier())->whereNotNull('merged_into_id')->exists()) {
            return PermissionSet::empty();
        }

        return PermissionSet::fromKeys((new PlatformAdminRole)->permissions());
    }

    public function cacheDiscriminator(string $panelId): string
    {
        return $panelId === 'admin' && $this->tenant->isPlatform() ? 'explicit-platform' : 'no-platform';
    }
}
