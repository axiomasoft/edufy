<?php

declare(strict_types=1);

namespace Messenger\Application\Policies;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Messenger\Contracts\GateDecision;
use Messenger\Contracts\GateDenyCode;
use Messenger\Domain\Enums\MessagePermission;
use Messenger\Domain\Models\MessagePolicy;

final readonly class ConnectionPolicyResolver
{
    public function __construct(private TenantContext $tenant) {}

    public function resolve(?string $schoolId, string $actorRole, string $targetRole): GateDecision
    {
        $policy = $this->findPolicy(schoolId: $schoolId, actorRole: $actorRole, targetRole: $targetRole);

        if ($policy === null) {
            return GateDecision::deny(code: GateDenyCode::PolicyMissing);
        }

        if ($policy->permission === MessagePermission::Forbidden) {
            return GateDecision::deny(code: GateDenyCode::PolicyForbidden);
        }

        return GateDecision::allow();
    }

    public function findPolicy(?string $schoolId, string $actorRole, string $targetRole): ?MessagePolicy
    {
        RuntimeOwnerAdmission::requireFor('community.application.policies.connectionpolicyresolver.findPolicy', 'community');
        if ($schoolId !== null) {
            /** @var MessagePolicy|null $schoolPolicy */
            $schoolPolicy = MessagePolicy::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'actor_role', operator: '=', value: $actorRole)
                ->where(column: 'target_role', operator: '=', value: $targetRole)
                ->first();

            if ($schoolPolicy !== null) {
                return $schoolPolicy;
            }
        }

        return $this->findPlatformPolicy(actorRole: $actorRole, targetRole: $targetRole);
    }

    public function findPlatformPolicy(string $actorRole, string $targetRole): ?MessagePolicy
    {
        RuntimeOwnerAdmission::requireFor('community.application.policies.connectionpolicyresolver.findPlatformPolicy', 'community');

        return $this->tenant->runFor(TenantKey::platform(), function () use ($actorRole, $targetRole): ?MessagePolicy {
            /** @var MessagePolicy|null $platformPolicy */
            $platformPolicy = MessagePolicy::query()
                ->whereNull(columns: 'school_id')
                ->where(column: 'actor_role', operator: '=', value: $actorRole)
                ->where(column: 'target_role', operator: '=', value: $targetRole)
                ->first();

            return $platformPolicy;
        });
    }

    public function effectivePermission(?string $schoolId, string $actorRole, string $targetRole): ?MessagePermission
    {
        return $this->findPolicy(schoolId: $schoolId, actorRole: $actorRole, targetRole: $targetRole)?->permission;
    }

    public function minTargetAge(?string $schoolId, string $actorRole, string $targetRole): ?int
    {
        $policy = $this->findPolicy(schoolId: $schoolId, actorRole: $actorRole, targetRole: $targetRole);

        return $policy?->min_target_age;
    }
}
