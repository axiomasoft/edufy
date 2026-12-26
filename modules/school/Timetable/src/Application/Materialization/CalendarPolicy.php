<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use LogicException;
use SchoolOrg\Contracts\ScheduleAudience;
use SchoolOrg\Contracts\ScheduleCalendarDay;
use Timetable\Domain\Enums\CalendarDayType;

final readonly class CalendarPolicy
{
    /**
     * @param  list<ScheduleCalendarDay>  $days
     * @return array{allowed: bool, weekday: int, mode: string}
     */
    public function resolve(ScheduleAudience $audience, array $days, int $weekday): array
    {
        $applicable = array_values(array_filter($days, fn (ScheduleCalendarDay $day): bool => $day->applies($audience)));
        $allowed = $audience->active;
        $mode = 'onsite';
        $movedWeekday = null;
        foreach ($applicable as $day) {
            if (in_array($day->type, [CalendarDayType::Holiday->value, CalendarDayType::Vacation->value], true)) {
                $allowed = false;
            }
            if ($day->type === CalendarDayType::StudyMoved->value) {
                if ($day->weekday === null || $day->weekday < 1 || $day->weekday > 7
                    || ($movedWeekday !== null && $movedWeekday !== $day->weekday)) {
                    throw new LogicException('Учебный перенос требует однозначный день недели 1–7.');
                }
                $movedWeekday = $day->weekday;
            }
            if (in_array($day->type, [CalendarDayType::Quarantine->value, CalendarDayType::Distance->value], true)) {
                $mode = 'remote';
            }
        }

        return ['allowed' => $allowed, 'weekday' => $movedWeekday ?? $weekday, 'mode' => $mode];
    }
}
