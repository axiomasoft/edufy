<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/NotificationChannel (owner: notifications); owning protocol not configured. */
enum NotificationChannel: string
{
    case InApp = 'inapp';
    case Push = 'push';
    case Email = 'email';
    case Sms = 'sms';
}
