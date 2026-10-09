<?php

declare(strict_types=1);

namespace Government\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class MinistryVettingNotificationRequested extends DomainEvent
{
    public static function name(): string
    {
        return 'gov.vetting_notification.requested';
    }
}
