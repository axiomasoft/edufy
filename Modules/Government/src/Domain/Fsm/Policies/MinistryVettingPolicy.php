<?php

declare(strict_types=1);

namespace Government\Domain\Fsm\Policies;

use Government\Authorization\MinistryContextualRoleGrantSource;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Identity\Contracts\AccountReader;
use Platform\Contracts\TenantContext;

final readonly class MinistryVettingPolicy
{
    public function __construct(private AccountReader $accounts, private TenantContext $tenant) {}

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function creation(?string $actorId, array $payload): bool
    {
        if (! $this->tenant->isPlatform() || $actorId === null || ! $this->accounts->exists(userId: $actorId)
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
        return $this->tenant->isPlatform() && $actorId !== null && $actorId === $subject['user_id'];
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    public function reviewer(?string $actorId, array $subject): bool
    {
        return $this->tenant->isPlatform() && $actorId !== null && $actorId !== $subject['user_id']
            && $this->accounts->isPlatformAdministrator(userId: $actorId);
    }

    public function system(?string $actorId): bool
    {
        return $this->tenant->isPlatform() && $actorId === null;
    }
}
