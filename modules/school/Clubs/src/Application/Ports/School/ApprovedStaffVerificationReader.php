<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/ApprovedStaffVerificationReader (owner: school); delegated locally inside cell school. */
interface ApprovedStaffVerificationReader
{
    public function forUserInSchool(string $userId, string $schoolId): ?ApprovedStaffVerificationData;
}
