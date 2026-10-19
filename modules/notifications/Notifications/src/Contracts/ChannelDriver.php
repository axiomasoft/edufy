<?php

declare(strict_types=1);

namespace Notifications\Contracts;

interface ChannelDriver
{
    public function channel(): NotificationChannel;

    public function deliver(NotificationDeliveryData $delivery): string;
}
