<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;

final readonly class LocalEventBus implements EventBus
{
    public function __construct(private OutboxWriter $outbox) {}

    public function publish(DomainEvent $event): void
    {
        $this->outbox->append($event);
    }
}
