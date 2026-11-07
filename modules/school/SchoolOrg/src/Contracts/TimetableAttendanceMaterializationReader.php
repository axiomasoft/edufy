<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * Owning Timetable schedule and LessonChange materialization reader for an exact class term [starts_on, ends_on] (I02 M5).
 */
interface TimetableAttendanceMaterializationReader
{
    public function read(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedRevision = null,
        ?string $expectedTeachingRevision = null,
        ?string $parityRule = null,
        ?string $windowFrom = null,
        ?string $windowTo = null,
        int $rowLimit = 10000,
    ): TimetableMaterializationManifest;
}
