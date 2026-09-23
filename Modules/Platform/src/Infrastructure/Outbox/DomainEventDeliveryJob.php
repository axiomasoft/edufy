<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** В queued payload только ID. Ошибка потребителя передаётся relay без queue retry и сырого exception. */
final class DomainEventDeliveryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public string $eventId, public string $claimToken, public string $consumerKey) {}

    public function handle(OutboxRelay $relay): void
    {
        try {
            $relay->deliver(eventId: $this->eventId, token: $this->claimToken, consumerKey: $this->consumerKey);
        } catch (Throwable $error) {
            $relay->fail(eventId: $this->eventId, token: $this->claimToken, error: $error);
        }
        // Kill/timeout до этого места восстанавливается по истечению claim, следующим sweep.
    }
}
