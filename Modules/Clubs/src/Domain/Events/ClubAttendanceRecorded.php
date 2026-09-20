<?php

declare(strict_types=1);

namespace Clubs\Domain\Events;

use Platform\Contracts\DomainEvent;

final class ClubAttendanceRecorded extends DomainEvent
{
    public static function name(): string
    {
        return 'clubs.attendance.recorded';
    }
}
