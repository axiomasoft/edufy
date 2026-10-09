<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/ApprovedStaffVerificationReader (owner: school); disposition pending:C1.1 (A2.5). */
interface ApprovedStaffVerificationReader
{
    public function forUserInSchool(string $userId, string $schoolId): ?ApprovedStaffVerificationData;
}
