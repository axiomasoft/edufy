<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * Owning Journal session universe and Timetable materialization closure verifier for [starts_on, ends_on] (I02 M5-M6).
 */
interface JournalAttendanceMaterializationClosureReader
{
    public function observe(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedClosureRevision = null,
        ?string $expectedSessionRevision = null,
        ?string $expectedScheduleRevision = null,
        ?string $parityRule = null,
        int $rowLimit = 10000,
    ): AttendanceMaterializationClosure;

    public function readQualified(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedClosureRevision = null,
        ?string $expectedSessionRevision = null,
        ?string $expectedScheduleRevision = null,
        ?string $parityRule = null,
        int $rowLimit = 10000,
    ): AttendanceMaterializationClosure;
}
