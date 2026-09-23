<?php

declare(strict_types=1);

namespace Timetable\Domain\Enums;

enum CalendarDayType: string
{
    case StudyMoved = 'study_moved';
    case Holiday = 'holiday';
    case Vacation = 'vacation';
    case Exam = 'exam';
    case Event = 'event';
    case Quarantine = 'quarantine';
    case Distance = 'distance';
}
