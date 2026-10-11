<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Outbox\Jobs\DeliveryJob;
use Edufy\Outbox\Relay;

class DomainEventDeliveryJob extends DeliveryJob
{
    public function handle(Relay $relay): void
    {
        try {
            $relay->deliver(eventId: $this->eventId, token: $this->claimToken, consumerKey: $this->consumerKey);
        } catch (\Throwable $error) {
            $relay->fail(eventId: $this->eventId, token: $this->claimToken, error: $error);
        }
    }
}
