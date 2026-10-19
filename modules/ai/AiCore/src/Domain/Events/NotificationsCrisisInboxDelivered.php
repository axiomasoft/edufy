<?php

declare(strict_types=1);

namespace AiCore\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** Decoder for an authenticated Notifications owner fact; AI cannot publish this name under its LOGIN. */
final class NotificationsCrisisInboxDelivered extends DomainEvent
{
    public static function name(): string
    {
        return 'notifications.crisis.inbox_delivered';
    }
}
