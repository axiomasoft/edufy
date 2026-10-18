<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\School\SchoolStaffDirectory;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class SchoolSchoolStaffDirectory implements SchoolStaffDirectory
{
    public function isStaff(string $userId): bool
    {
        throw new CapabilityUnavailable('moderation.school.school_staff_directory.isStaff', 'school', 'pending:moderation.school.school_staff_directory.isStaff');
    }
}
