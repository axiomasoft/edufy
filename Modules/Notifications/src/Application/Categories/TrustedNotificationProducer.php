<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Contracts\NotificationProducer;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;

final class TrustedNotificationProducer implements NotificationProducer
{
    private ?string $eventOwner = null;

    public function __construct(private readonly ModuleIdentity|false|null $identity = null, private readonly EventRegistry|false|null $events = null) {}

    public function module(): string
    {
        return $this->eventOwner ?? NotificationsAdmission::resolve($this->identity, \Notifications\Application\Categories\ModuleIdentity::class)->caller();
    }

    /** Only the Notifications domain-event adapter attests a validated registry source. */
    public function forEvent(EventEnvelopeData $event, callable $operation): void
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['class'] ?? null;
        if ($caller !== RouteDomainEventListener::class) {
            throw new \LogicException('Only the domain-event adapter can attest an event producer.');
        }
        NotificationsAdmission::require('notifications.events.attest');
        $definition = NotificationsAdmission::resolve($this->events, \Edufy\Kernel\Events\EventRegistry::class)->definition(name: $event->name, version: $event->schemaVersion);
        $previous = $this->eventOwner;
        $this->eventOwner = NotificationsAdmission::resolve($this->identity, \Notifications\Application\Categories\ModuleIdentity::class)->shortFor(name: $definition['owner_module']);
        try {
            $operation();
        } finally {
            $this->eventOwner = $previous;
        }
    }
}
