<?php

declare(strict_types=1);

namespace Government\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/NotificationChannel (owner: notifications); calls stay within the notifications owner boundary. */
enum NotificationChannel: string
{
    case InApp = 'inapp';
    case Push = 'push';
    case Email = 'email';
    case Sms = 'sms';
}
