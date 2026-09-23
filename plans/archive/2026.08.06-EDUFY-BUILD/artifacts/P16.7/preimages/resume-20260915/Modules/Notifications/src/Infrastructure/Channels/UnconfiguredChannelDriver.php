<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Channels;

use Identity\Domain\Models\User;
use LogicException;
use Notifications\Contracts\ChannelDriver;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;

final readonly class UnconfiguredChannelDriver implements ChannelDriver
{
    public function __construct(private NotificationChannel $channel) {}

    public function channel(): NotificationChannel
    {
        return $this->channel;
    }

    public function deliver(User $user, Notification $notification): void
    {
        throw new LogicException("Канал {$this->channel->value} не сконфигурирован.");
    }
}
