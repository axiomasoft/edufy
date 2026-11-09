<?php

declare(strict_types=1);

namespace Edufy\Outbox\Jobs;

use Edufy\Outbox\Relay;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** tries=1. Retry state belongs to the delivery protocol, not to a second queue cycle. */
class DeliveryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public string $eventId, public string $claimToken, public string $consumerKey) {}

    public function handle(Relay $relay): void
    {
        $relay->consumeLocal($this->consumerKey);
    }
}
