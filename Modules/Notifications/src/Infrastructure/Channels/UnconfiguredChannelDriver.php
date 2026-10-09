<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Channels;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use LogicException;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationDeliveryData;

final readonly class UnconfiguredChannelDriver implements ChannelDriver
{
    public function __construct(private NotificationChannel $channel) {}

    public function channel(): NotificationChannel
    {
        return $this->channel;
    }

    public function deliver(NotificationDeliveryData $delivery): string
    {
        NotificationsAdmission::require('notifications.channels.'.$this->channel->value);
        throw new LogicException("Канал {$this->channel->value} не сконфигурирован.");
    }
}
