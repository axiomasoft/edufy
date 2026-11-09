<?php

declare(strict_types=1);

namespace Timetable\Contracts;

interface LessonScheduleSlotReader
{
    public function read(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $periodId = null,
        ?string $expectedScheduleRevision = null,
    ): LessonScheduleSlotObservation;
}
