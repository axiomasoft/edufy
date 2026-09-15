<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Channels;

use LogicException;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationDeliveryData;
use Notifications\Domain\Enums\NotificationChannel;

final readonly class UnconfiguredChannelDriver implements ChannelDriver
{
    public function __construct(private NotificationChannel $channel) {}

    public function channel(): NotificationChannel
    {
        return $this->channel;
    }

    public function deliver(NotificationDeliveryData $delivery): string
    {
        throw new LogicException("Канал {$this->channel->value} не сконфигурирован.");
    }
}
