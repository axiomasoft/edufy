<?php

declare(strict_types=1);

namespace Clubs\Application\Materialization;

use Clubs\Application\Ports\School\ScheduleSource;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class CalendarFilter
{
    public function __construct(private ScheduleSource|\Closure|null $calendar = null) {}

    public function skips(string $date, bool $followSchoolCalendar): bool
    {
        if (! $followSchoolCalendar) {
            return false;
        }

        RuntimeOwnerAdmission::requireFor('school.sessions.calendar', 'school');

        foreach (RuntimeOwnerAdmission::resolveCollaborator($this->calendar, ScheduleSource::class)->calendar(date: $date) as $day) {
            if ($day->classId === null && $day->grade === null && in_array($day->type, ['holiday', 'vacation'], true)) {
                return true;
            }
        }

        return false;
    }
}
