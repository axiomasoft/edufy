<?php

declare(strict_types=1);

namespace Government\Authorization;

use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Registry\Contracts\GrantPriority;
use AzGuard\Registry\Contracts\GrantSource;
use AzGuard\Registry\Sources\ClassRoleGrantSource;
use AzGuard\Registry\Values\PermissionSet;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

final readonly class MinistryContextualRoleGrantSource implements GrantSource
{
    public function __construct(
        private AuthorizationContextManager|\Closure|null $contexts = null,
        private ClassRoleGrantSource|\Closure|null $classRoles = null,
    ) {}

    #[Override]
    public function permissionsFor(Authenticatable $user, string $panelId): PermissionSet
    {
        if ($panelId !== 'gov') {
            return PermissionSet::empty();
        }

        // The registered source is a singleton; context belongs to the current scope.
        $context = GovernmentAdmission::resolve($this->contexts, AuthorizationContextManager::class)->current(panelId: 'gov');
        if ($context === null || $context->contextType !== 'ministry') {
            return PermissionSet::empty();
        }

        $membership = MinistryStaff::query()
            ->where(column: 'user_id', operator: '=', value: $user->getAuthIdentifier())
            ->where(column: 'ministry_id', operator: '=', value: (string) $context->contextId)
            ->where('is_active', true)
            ->first();

        if ($membership === null || ! $this->membershipGrantsRole(membership: $membership)) {
            return PermissionSet::empty();
        }

        $role = new MinistryOfficialRole;
        $keys = GovernmentAdmission::resolve($this->classRoles, ClassRoleGrantSource::class)->resolveFor(roleLogic: $role, panelId: 'gov');

        return PermissionSet::fromKeys($keys);
    }

    #[Override]
    public function priority(): int
    {
        return GrantPriority::ContextualRole->value;
    }

    public function membershipGrantsRole(MinistryStaff $membership): bool
    {
        $membership = MinistryStaff::query()->find($membership->id);
        if ($membership === null || ! $membership->is_active) {
            return false;
        }

        if ($membership->revoked_at !== null) {
            return false;
        }

        return $membership->expires_at !== null
            && $membership->expires_at->toDateString() >= today()->toDateString()
            && $membership->verification_id !== null
            && MinistryStaffVerification::query()->whereKey($membership->verification_id)
                ->where('user_id', $membership->user_id)->where('ministry_id', $membership->ministry_id)
                ->where('status', 'approved')->exists();
    }
}
