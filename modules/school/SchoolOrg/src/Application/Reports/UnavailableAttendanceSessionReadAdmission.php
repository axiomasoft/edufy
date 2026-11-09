<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\SessionInventoryUnavailable;

final class UnavailableAttendanceSessionReadAdmission implements AttendanceSessionReadAdmission
{
    public function assertCurrent(string $actorId, ClassTermContext $context): void
    {
        throw new SessionInventoryUnavailable('report_session_read_admission_unavailable');
    }
}
