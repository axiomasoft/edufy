<?php

declare(strict_types=1);

namespace Notifications\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** Native inbox persistence only; never evidence of a human read or an external channel. */
final class CrisisInboxDelivered extends DomainEvent
{
    public static function name(): string
    {
        return 'notifications.crisis.inbox_delivered';
    }
}
