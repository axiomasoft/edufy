<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\GroupMembershipIntervalsUnavailable;

final class UnavailableAttendanceGroupMembershipReadAdmission implements AttendanceGroupMembershipReadAdmission
{
    public function assertCurrent(string $actorId, ClassTermContext $context): void
    {
        throw new GroupMembershipIntervalsUnavailable('report_group_membership_read_admission_unavailable');
    }
}
