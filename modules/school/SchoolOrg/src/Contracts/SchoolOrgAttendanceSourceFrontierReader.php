<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * Owning SchoolOrg baseline and change-frontier verifier for context, calendar, teaching and dated group memberships (I02 M2-M4).
 */
interface SchoolOrgAttendanceSourceFrontierReader
{
    public function observe(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision = null,
        ?string $expectedMembershipRevision = null,
        ?string $expectedTeachingRevision = null,
        int $rowLimit = 10000,
    ): AttendanceSourceFrontier;

    public function readQualified(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision = null,
        ?string $expectedMembershipRevision = null,
        ?string $expectedTeachingRevision = null,
        int $rowLimit = 10000,
    ): AttendanceSourceFrontier;
}
