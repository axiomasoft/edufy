<?php

declare(strict_types=1);

namespace Timetable\Domain\Enums;

enum LessonChangeType: string
{
    case Cancelled = 'cancelled';
    case Substituted = 'substituted';
    case RoomChanged = 'room_changed';
    case Moved = 'moved';
    case Added = 'added';
}
