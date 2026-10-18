<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/NotificationChannel (owner: notifications); owner integration pending. */
enum NotificationChannel: string
{
    case InApp = 'inapp';
    case Push = 'push';
    case Email = 'email';
    case Sms = 'sms';
}
