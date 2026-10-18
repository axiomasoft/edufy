<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\School\SchoolStaffDirectory;

/** A2.4: school capability is not available in the moderation service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolSchoolStaffDirectory implements SchoolStaffDirectory
{
    public function isStaff(string $userId): bool
    {
        throw new CapabilityUnavailable('moderation.school.school_staff_directory.isStaff', 'school', 'pending:moderation.school.school_staff_directory.isStaff');
    }
}
