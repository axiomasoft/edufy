<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/ApprovedStaffVerificationData (owner: school); owning School protocol pending. */
final readonly class ApprovedStaffVerificationData
{
    public function __construct(public string $verificationId, public string $userId, public string $schoolId) {}
}
