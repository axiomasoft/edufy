<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Actions;

use Government\Domain\Ministry\Services\MinistryStaffService;
use Government\Domain\Models\MinistryStaff;

final readonly class RevokeMinistryMembership
{
    public function __construct(private MinistryStaffService $staff) {}

    public function execute(
        MinistryStaff $membership,
        ?string $actorId = null,
        ?string $revokedAt = null,
    ): MinistryStaff {
        return $this->staff->revoke(
            membership: $membership,
            actorId: $actorId,
            revokedAt: $revokedAt,
        );
    }
}
