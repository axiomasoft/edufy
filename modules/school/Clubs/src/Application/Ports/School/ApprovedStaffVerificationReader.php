<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/ApprovedStaffVerificationReader (owner: school); owning School protocol pending. */
interface ApprovedStaffVerificationReader
{
    public function forUserInSchool(string $userId, string $schoolId): ?ApprovedStaffVerificationData;
}
