<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Listeners;

use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Contracts\NotificationBus;
use Notifications\Domain\Enums\NotificationCategory;
use Platform\Contracts\EventEnvelopeData;

final readonly class RouteDomainEventListener
{
    public function __construct(
        private EventRoutingRegistry $routing,
        private ResolveRecipients $recipients,
        private NotificationBus $notifications,
    ) {}

    public function handle(EventEnvelopeData $event): void
    {
        $route = $this->routing->routeFor(eventName: $event->name);
        $category = NotificationCategory::from($route['category']);

        foreach ($this->recipients->resolve(event: $event, route: $route) as $user) {
            $this->notifications->notify(user: $user, category: $category, payload: ['event_id' => $event->eventId, 'event_name' => $event->name], schoolId: $event->schoolId);
        }
    }
}
