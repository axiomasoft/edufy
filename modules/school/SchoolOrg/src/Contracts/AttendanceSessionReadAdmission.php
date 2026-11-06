<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Trusted current report-specific Journal source admission; roster permission cannot satisfy it. */
interface AttendanceSessionReadAdmission
{
    public function assertCurrent(string $actorId, ClassTermContext $context): void;
}
