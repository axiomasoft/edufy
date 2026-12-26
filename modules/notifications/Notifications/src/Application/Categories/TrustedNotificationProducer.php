<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Notifications\Contracts\NotificationProducer;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;

final class TrustedNotificationProducer implements NotificationProducer
{
    private ?string $eventOwner = null;

    public function __construct(private readonly EmitterOwnership $ownership) {}

    public function module(): string
    {
        return $this->eventOwner ?? throw new \LogicException('Notification producer requires an attested domain event.');
    }

    /** Only the Notifications domain-event adapter attests a validated registry source. */
    public function forEvent(EventEnvelopeData $event, string $category, callable $operation): void
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['class'] ?? null;
        if ($caller !== RouteDomainEventListener::class) {
            throw new \LogicException('Only the domain-event adapter can attest an event producer.');
        }
        RuntimeOwnerAdmission::requireFor('notifications.events.attest', 'notifications');
        $previous = $this->eventOwner;
        $this->eventOwner = $this->ownership->assertEvent($event, $category);
        try {
            $operation();
        } finally {
            $this->eventOwner = $previous;
        }
    }
}
