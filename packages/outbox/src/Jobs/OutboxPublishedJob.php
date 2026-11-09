<?php

declare(strict_types=1);

namespace Edufy\Outbox\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Queue proof that a worker took a job produced from the outbox. tries=1: the queue is not a second retry owner. */
final class OutboxPublishedJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $eventId) {}

    public function handle(): void
    {
        // Durable publication is the outbox row plus the integration publication. This job is not an external effect.
    }
}
