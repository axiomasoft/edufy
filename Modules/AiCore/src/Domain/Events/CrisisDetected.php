<?php

declare(strict_types=1);

namespace AiCore\Domain\Events;

use Platform\Contracts\DomainEvent;

final class CrisisDetected extends DomainEvent
{
    public static function name(): string
    {
        return 'aicore.crisis.detected';
    }
}
