<?php

declare(strict_types=1);

namespace Notifications\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** Local decoder only; authenticated sender ownership is enforced by integration transport. */
final class AiCrisisDetected extends DomainEvent
{
    public static function name(): string
    {
        return 'aicore.crisis.detected';
    }
}
