<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\School\ApprovedStaffVerificationData;
use Clubs\Application\Ports\School\ApprovedStaffVerificationReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: school capability is not available in the academy service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolApprovedStaffVerificationReader implements ApprovedStaffVerificationReader
{
    public function forUserInSchool(string $userId, string $schoolId): ?ApprovedStaffVerificationData
    {
        throw new CapabilityUnavailable('academy.school.approved_staff_verification_reader.forUserInSchool', 'school', 'pending:academy.school.approved_staff_verification_reader.forUserInSchool');
    }
}
