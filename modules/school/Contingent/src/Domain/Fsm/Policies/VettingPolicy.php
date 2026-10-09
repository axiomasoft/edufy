<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Policies;

use Contingent\Application\Ports\Identity\SchoolPermissionReader;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Illuminate\Contracts\Container\Container;

final readonly class VettingPolicy
{
    public function __construct(private Container $container) {}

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
        return $actorId !== null
            && in_array($actorId, $this->permissions()->actorIdsFor(permission: 'app.contingent.vetting.review'), true);
    }

    /** @param array<string, mixed> $subject */
    public function system(?string $actorId, array $subject): bool
    {
        return $actorId === null || $actorId === 'system';
    }

    private function permissions(): SchoolPermissionReader
    {
        /** @var SchoolPermissionReader */
        return $this->container->make(SchoolPermissionReader::class);
    }
}
