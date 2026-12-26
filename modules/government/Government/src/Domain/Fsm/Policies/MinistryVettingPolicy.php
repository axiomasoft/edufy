<?php

declare(strict_types=1);

namespace Government\Domain\Fsm\Policies;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ports\Identity\AccountReader;
use Government\Contracts\VettingOwnerFacts;
use Government\Domain\Authorization\MinistryContextualRoleGrantSource;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;

final readonly class MinistryVettingPolicy
{
    public function __construct(private AccountReader|\Closure|null $accounts = null, private TenantContext|\Closure|null $tenant = null) {}

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function creation(?string $actorId, array $payload): bool
    {
        RuntimeOwnerAdmission::requireFor('government.vetting.execute', null);
        if (! $this->tenant()->isPlatform() || $actorId === null || ! app(VettingOwnerFacts::class)->exists($actorId,
            fn (): bool => RuntimeOwnerAdmission::resolveCollaborator($this->accounts, AccountReader::class)->exists(userId: $actorId))
            || ! Ministry::query()->whereKey($payload['ministry_id'])->exists()) {
            return false;
        }
        if ($actorId === $payload['user_id']) {
            return true;
        }
        $membership = MinistryStaff::query()->where('user_id', $actorId)->where('ministry_id', $payload['ministry_id'])->where('is_active', true)->first();

        return $membership !== null && app(MinistryContextualRoleGrantSource::class)->membershipGrantsRole(membership: $membership);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    public function applicant(?string $actorId, array $subject): bool
    {
        return $this->tenant()->isPlatform() && $actorId !== null && $actorId === $subject['user_id'];
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    public function reviewer(?string $actorId, array $subject): bool
    {
        RuntimeOwnerAdmission::requireFor('government.vetting.execute', null);

        return $this->tenant()->isPlatform() && $actorId !== null && $actorId !== $subject['user_id']
            && app(VettingOwnerFacts::class)->administrator($actorId,
                fn (): bool => RuntimeOwnerAdmission::resolveCollaborator($this->accounts, AccountReader::class)->isPlatformAdministrator(userId: $actorId));
    }

    public function system(?string $actorId): bool
    {
        return $this->tenant()->isPlatform() && $actorId === null;
    }

    private function tenant(): TenantContext
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class);
    }
}
