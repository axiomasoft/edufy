<?php

declare(strict_types=1);

namespace Notifications\Contracts;

/** Драйвер обязан идемпотентно принять deliveryKey и вернуть устойчивое подтверждение. */
final readonly class NotificationDeliveryData
{
    public function __construct(public NotificationData $notification, public string $deliveryKey) {}
}
