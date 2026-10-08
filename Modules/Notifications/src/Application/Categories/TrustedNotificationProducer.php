<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Notifications\Contracts\NotificationProducer;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Platform\Contracts\EventEnvelopeData;
use Platform\Contracts\EventRegistry;

final class TrustedNotificationProducer implements NotificationProducer
{
    private ?string $eventOwner = null;

    public function __construct(private readonly ModuleIdentity $identity, private readonly EventRegistry $events) {}

    public function module(): string
    {
        return $this->eventOwner ?? $this->identity->caller();
    }

    /** Only the Notifications domain-event adapter attests a validated registry source. */
    public function forEvent(EventEnvelopeData $event, callable $operation): void
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['class'] ?? null;
        if ($caller !== RouteDomainEventListener::class) {
            throw new \LogicException('Only the domain-event adapter can attest an event producer.');
        }
        $definition = $this->events->definition(name: $event->name, version: $event->schemaVersion);
        $previous = $this->eventOwner;
        $this->eventOwner = $this->identity->shortFor(name: $definition['owner_module']);
        try {
            $operation();
        } finally {
            $this->eventOwner = $previous;
        }
    }
}
