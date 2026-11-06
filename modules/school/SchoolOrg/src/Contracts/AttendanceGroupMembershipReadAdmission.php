<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Trusted current report-specific admission, independent of roster/session grants. */
interface AttendanceGroupMembershipReadAdmission
{
    public function assertCurrent(string $actorId, ClassTermContext $context): void;
}
