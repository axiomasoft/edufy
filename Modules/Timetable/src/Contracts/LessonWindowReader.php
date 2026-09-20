<?php

declare(strict_types=1);

namespace Timetable\Contracts;

use DateTimeImmutable;

interface LessonWindowReader
{
    public function effectiveForInterval(string $schoolId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): LessonWindowReadResult;

    /** @param list<LessonPeriodRequest> $requests */
    public function periodWindows(string $schoolId, array $requests): LessonWindowReadResult;
}
