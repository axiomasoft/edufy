<?php

declare(strict_types=1);

namespace Edufy\Outbox\Jobs;

use Edufy\Outbox\Relay;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Queued payload is only the event id. The relay owns retries; this job does not. */
class DeliveryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public string $eventId, public string $claimToken, public string $consumerKey) {}

    public function handle(Relay $relay): void
    {
        try {
            $relay->deliver(eventId: $this->eventId, token: $this->claimToken, consumerKey: $this->consumerKey);
        } catch (Throwable $error) {
            $relay->fail(eventId: $this->eventId, token: $this->claimToken, error: $error);
        }
    }
}
