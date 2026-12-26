<?php

declare(strict_types=1);

namespace Government\Infrastructure\Authorization;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use Government\Domain\Authorization\GovPermission;
use Government\Domain\Authorization\MinistryContextualRoleGrantSource;
use Government\Domain\Models\MinistryStaff;

/** Ministry rights come from government tables. Identity is not read. */
final class MinistryGrantSource implements ProvidesGrants, ProvidesPermissions
{
    public function __construct(private readonly MinistryContextualRoleGrantSource $rules) {}

    public function id(): string
    {
        return 'ministry_staff';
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
        if ($panel->id() !== 'gov') {
            return;
        }
        foreach (GovPermission::cases() as $permission) {
            yield new PermissionDefinition(local: $permission->value, authority: PermissionAuthority::Grants, case: $permission);
        }
    }

    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        if ($context->panel()->id() !== 'gov' || $subject->type() !== 'account') {
            return;
        }
        foreach ($scopes as $scope) {
            if ($scope->context->isGlobal() || $scope->context->id() === null) {
                continue;
            }
            $membership = MinistryStaff::query()
                ->where('user_id', $subject->id())
                ->where('ministry_id', $scope->context->id())
                ->first();
            if ($membership === null || ! $this->rules->membershipGrantsRole($membership)) {
                continue;
            }
            foreach (GovPermission::cases() as $permission) {
                yield Grant::of(
                    pattern: PermissionPattern::of('gov', $permission->value),
                    source: $this->id(),
                    scope: $scope,
                );
            }
        }
    }
}
