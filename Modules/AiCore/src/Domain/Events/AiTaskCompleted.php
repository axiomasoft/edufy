<?php

declare(strict_types=1);

namespace AiCore\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class AiTaskCompleted extends DomainEvent
{
    public static function name(): string
    {
        return 'aicore.task.completed';
    }
}
