<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/NotificationChannel (owner: notifications); owning notifications protocol unavailable. */
enum NotificationChannel: string
{
    case InApp = 'inapp';
    case Push = 'push';
    case Email = 'email';
    case Sms = 'sms';
}
