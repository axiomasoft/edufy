<?php

declare(strict_types=1);

namespace Government\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/NotificationChannel (owner: notifications); disposition pending:B5.1 (A2.5). */
enum NotificationChannel: string
{
    case InApp = 'inapp';
    case Push = 'push';
    case Email = 'email';
    case Sms = 'sms';
}
