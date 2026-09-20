<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Actions;

use Government\Domain\Ministry\Services\MinistryStaffService;
use Government\Domain\Models\MinistryStaff;

final readonly class GrantMinistryMembership
{
    public function __construct(private MinistryStaffService $staff) {}

    public function execute(
        string $userId,
        string $ministryId,
        ?string $position = null,
        ?string $actorId = null,
    ): MinistryStaff {
        return $this->staff->grant(
            userId: $userId,
            ministryId: $ministryId,
            position: $position,
            actorId: $actorId,
        );
    }
}
