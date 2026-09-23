<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Listeners;

use DateInterval;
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

        $recipients = $this->recipients->resolve(event: $event, route: $route);
        foreach ($recipients as $user) {
            $this->notifications->notify(user: $user, category: $category, payload: ['event_id' => $event->eventId, 'event_name' => $event->name], schoolId: $event->schoolId);
        }
        if (! isset($route['visibility']) || $event->schoolId === null) {
            return;
        }
        $delivered = array_flip(array_map(static fn ($user): string => (string) $user->id, $recipients));
        $entityField = $route['entity_field'] ?? null;
        $entityId = $entityField === null ? null : $event->payload[$entityField] ?? null;
        if (! is_string($entityId) || $entityId === '') {
            return;
        }
        foreach ($this->recipients->potentialParentIds(event: $event, route: $route) as $parentId) {
            if (isset($delivered[$parentId])) {
                continue;
            }
            $this->notifications->deferParentNotification(parentId: $parentId, schoolId: $event->schoolId, category: $category, payload: ['event_id' => $event->eventId, 'event_name' => $event->name], dueAt: $event->occurredAt->add(new DateInterval('PT24H')), visibility: $route['visibility'], entityId: $entityId);
        }
    }
}
