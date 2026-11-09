<?php

declare(strict_types=1);

namespace Platform\Application\Events;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Platform\Infrastructure\Outbox\OutboxWriter;

final readonly class PublishDomainEvent implements EventBus
{
    public function __construct(private OutboxWriter $outbox) {}

    public function publish(DomainEvent $event): void
    {
        $this->outbox->append($event);
    }
}
