<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * After-commit wake-up of the owner's relay (dispatched by OutboxWriter on a real queue). It only shortens latency:
 * the scheduler's `outbox:relay` remains the backstop for a wake-up lost between commit and dispatch.
 */
final class RelayOutboxJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function handle(OutboxRelay $relay): void
    {
        $relay->sweep();
    }
}
