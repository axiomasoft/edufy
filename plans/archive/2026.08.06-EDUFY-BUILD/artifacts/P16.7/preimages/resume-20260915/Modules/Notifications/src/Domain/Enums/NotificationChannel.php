<?php

declare(strict_types=1);

namespace Notifications\Domain\Enums;

enum NotificationChannel: string
{
    case InApp = 'inapp';
    case Push = 'push';
    case Email = 'email';
    case Sms = 'sms';
}
