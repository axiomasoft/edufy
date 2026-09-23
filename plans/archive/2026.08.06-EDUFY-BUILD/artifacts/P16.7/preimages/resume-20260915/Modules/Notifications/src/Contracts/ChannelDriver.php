<?php

declare(strict_types=1);

namespace Notifications\Contracts;

use Identity\Domain\Models\User;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;

interface ChannelDriver
{
    public function channel(): NotificationChannel;

    public function deliver(User $user, Notification $notification): void;
}
