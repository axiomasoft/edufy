<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * Trusted current principal + report object/action/assignment + processing-policy admission.
 * No body permission/policy flags. Default unavailable; existing Contingent grants do not implement it.
 * Called outside SQL transactions, before sensitive source IO and before returning its result.
 */
interface AttendanceRosterReadAdmission
{
    public function assertCurrent(string $actorId, ClassTermContext $context): void;
}
