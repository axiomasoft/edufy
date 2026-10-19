<?php

declare(strict_types=1);

namespace Clubs\Application\Materialization;

use Clubs\Application\Ports\School\ScheduleSource;
use Clubs\Infrastructure\Composition\AcademyAdmission;

final readonly class CalendarFilter
{
    public function __construct(private ScheduleSource|\Closure|null $calendar = null) {}

    public function skips(string $date, bool $followSchoolCalendar): bool
    {
        if (! $followSchoolCalendar) {
            return false;
        }

        AcademyAdmission::require('academy.sessions.calendar');

        foreach (AcademyAdmission::resolve($this->calendar, ScheduleSource::class)->calendar(date: $date) as $day) {
            if ($day->classId === null && $day->grade === null && in_array($day->type, ['holiday', 'vacation'], true)) {
                return true;
            }
        }

        return false;
    }
}
