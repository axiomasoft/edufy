<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use Identity\Domain\Models\User;

/**
 * Identity-local admin permissions only: account.merge and school.create.
 * A platform-admin flag may grant those two. It does not grant school, ministry or club object rights.
 */
final class PlatformAdminGrantSource implements ProvidesGrants, ProvidesPermissions
{
    public function id(): string
    {
        return 'platform_admin';
    }

    public function isDynamic(): bool
    {
        return false;
    }

    public function volatility(): Volatility
    {
        return Volatility::Volatile;
    }

    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        if ($panel->id() !== 'admin') {
            return;
        }
        yield new PermissionDefinition(local: AdminPermission::AccountMerge->value, authority: PermissionAuthority::Grants);
        yield new PermissionDefinition(local: AdminPermission::SchoolCreate->value, authority: PermissionAuthority::Grants);
    }

    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        if ($context->panel()->id() !== 'admin' || $subject->type() !== 'identity_user') {
            return;
        }
        $user = User::query()->find($subject->id());
        if ($user === null || ! $user->is_platform_admin || $user->merged_into_id !== null || $user->blocked_at !== null || $user->deleted_at !== null) {
            return;
        }
        foreach ([AdminPermission::AccountMerge, AdminPermission::SchoolCreate] as $permission) {
            yield Grant::of(
                pattern: PermissionPattern::of('admin', $permission->value),
                source: $this->id(),
                scope: AccessScope::in(TenantRef::global()),
            );
        }
    }
}
