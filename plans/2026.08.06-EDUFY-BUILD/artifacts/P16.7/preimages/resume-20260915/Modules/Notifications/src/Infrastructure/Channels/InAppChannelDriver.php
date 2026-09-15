<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Channels;

use Identity\Domain\Models\User;
use Notifications\Contracts\ChannelDriver;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;

final class InAppChannelDriver implements ChannelDriver
{
    public function channel(): NotificationChannel
    {
        return NotificationChannel::InApp;
    }

    public function deliver(User $user, Notification $notification): void {}
}
