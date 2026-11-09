<?php

declare(strict_types=1);

namespace Contingent\Contracts;

final readonly class ApprovedStaffVerificationData
{
    public function __construct(public string $verificationId, public string $userId, public string $schoolId) {}
}
