<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Events;

use Platform\Contracts\DomainEvent;

final class ModuleStatusChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'studio.module.status_changed';
    }
}
