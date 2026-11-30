<?php

declare(strict_types=1);

namespace Messenger\Application\Realtime;

interface RealtimeAlertPublisher
{
    /** @param array<string, string> $alert */
    public function publish(string $deliveryId, string $channel, array $alert): void;
}
