<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Channels;

use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationDeliveryData;
use Notifications\Domain\Enums\NotificationChannel;

final class InAppChannelDriver implements ChannelDriver
{
    public function channel(): NotificationChannel
    {
        return NotificationChannel::InApp;
    }

    public function deliver(NotificationDeliveryData $delivery): string
    {
        return $delivery->deliveryKey;
    }
}
