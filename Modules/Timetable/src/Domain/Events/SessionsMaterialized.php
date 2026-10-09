<?php

declare(strict_types=1);

namespace Timetable\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class SessionsMaterialized extends DomainEvent
{
    public static function name(): string
    {
        return 'timetable.sessions.materialized';
    }
}
