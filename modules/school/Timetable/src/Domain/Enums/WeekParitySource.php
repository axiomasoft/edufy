<?php

declare(strict_types=1);

namespace Timetable\Domain\Enums;

/** Source used to compute odd/even week parity for lesson windows. */
enum WeekParitySource: string
{
    case IsoCalendarWeek = 'iso_calendar_week';
    case TermRelative = 'term_relative';
}
