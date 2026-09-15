<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Policies;

use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;

final readonly class VettingPolicy
{
    /** @param array<string, mixed> $payload */
    public function applicant(?string $actorId, array $payload): bool
    {
        if ($actorId === null) {
            return false;
        }
        if ($actorId === ($payload['user_id'] ?? null)) {
            return true;
        }

        return (
            is_string($payload['school_staff_id'] ?? null)
            && SchoolStaff::query()->whereKey($payload['school_staff_id'])->where('user_id', $actorId)->exists()
        ) || (
            is_string($payload['id'] ?? null)
            && StaffVerification::query()->whereKey($payload['id'])->whereHas('schoolStaff', fn ($query) => $query->where('user_id', $actorId))->exists()
        );
    }

    /** @param array<string, mixed> $subject */
    public function reviewer(?string $actorId, array $subject): bool
    {
        return $actorId !== null && SchoolStaff::query()->where('user_id', $actorId)->where('school_id', $subject['school_id'] ?? null)->where('is_active', true)->whereIn('position', ['Admin', 'Director'])->exists();
    }

    /** @param array<string, mixed> $subject */
    public function system(?string $actorId, array $subject): bool
    {
        return $actorId === null || $actorId === 'system';
    }
}
