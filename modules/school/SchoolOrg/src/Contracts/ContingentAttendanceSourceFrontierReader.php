<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * Owning Contingent baseline and change-frontier verifier for class/school enrollment intervals and leave episodes (I02 M1).
 */
interface ContingentAttendanceSourceFrontierReader
{
    public function observe(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision = null,
        ?string $expectedRosterRevision = null,
        int $rowLimit = 10000,
    ): AttendanceSourceFrontier;

    public function readQualified(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision = null,
        ?string $expectedRosterRevision = null,
        int $rowLimit = 10000,
    ): AttendanceSourceFrontier;
}
