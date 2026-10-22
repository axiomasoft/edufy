<?php

declare(strict_types=1);

namespace Contingent\Contracts;

use Carbon\CarbonImmutable;

/** $updatedAt is the newest updated_at of the approved verification and its active staff row. */
final readonly class ApprovedStaffFact
{
    public function __construct(public string $verificationId, public string $userId, public string $schoolId, public CarbonImmutable $updatedAt) {}
}
