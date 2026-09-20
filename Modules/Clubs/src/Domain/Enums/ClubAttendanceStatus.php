<?php

declare(strict_types=1);

namespace Clubs\Domain\Enums;

enum ClubAttendanceStatus: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Late = 'late';
    case Excused = 'excused';
}
