<?php

declare(strict_types=1);

namespace Clubs\Application\Materialization;

use SchoolOrg\Contracts\ScheduleSource;

final readonly class CalendarFilter
{
    public function __construct(private ScheduleSource $calendar) {}

    public function skips(string $date, bool $followSchoolCalendar): bool
    {
        if (! $followSchoolCalendar) {
            return false;
        }

        foreach ($this->calendar->calendar(date: $date) as $day) {
            if ($day->classId === null && $day->grade === null && in_array($day->type, ['holiday', 'vacation'], true)) {
                return true;
            }
        }

        return false;
    }
}
