<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;

/** Owner-local EventBus of every service with a schema (B1.1; replaces the runtime UnavailableEventBus stub). */
final readonly class OutboxEventBus implements EventBus
{
    public function __construct(private OutboxWriter $outbox) {}

    public function publish(DomainEvent $event): void
    {
        $this->outbox->append($event);
    }
}
