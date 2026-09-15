<?php

declare(strict_types=1);

namespace Notifications\Contracts;

use Notifications\Domain\Enums\NotificationChannel;

interface ChannelDriver
{
    public function channel(): NotificationChannel;

    public function deliver(NotificationDeliveryData $delivery): string;
}
