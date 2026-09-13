<?php

declare(strict_types=1);

namespace Timetable\Domain\Events;

use Platform\Contracts\DomainEvent;

final class SessionsMaterialized extends DomainEvent
{
    public static function name(): string
    {
        return 'timetable.sessions.materialized';
    }
}
