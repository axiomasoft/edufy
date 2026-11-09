<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use LogicException;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;

/** No production report-specific permission/policy protocol has been admitted yet. */
final class UnavailableAttendanceRosterReadAdmission implements AttendanceRosterReadAdmission
{
    public function assertCurrent(string $actorId, ClassTermContext $context): void
    {
        throw new LogicException('report_roster_read_admission_unavailable');
    }
}
