<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Listeners;

use Journal\Contracts\NotificationAudienceReader;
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
        private NotificationAudienceReader $audience,
    ) {}

    public function handle(EventEnvelopeData $event): void
    {
        $route = $this->routing->routeFor(eventName: $event->name);
        $category = NotificationCategory::from($route['category']);

        $recipients = $this->recipients->resolve(event: $event, route: $route);
        foreach ($recipients as $recipientId) {
            $this->notifications->notify(recipientId: $recipientId, category: $category, payload: ['event_id' => $event->eventId, 'event_name' => $event->name], schoolId: $event->schoolId);
        }
        if (! isset($route['visibility']) || $event->schoolId === null) {
            return;
        }
        $delivered = array_flip($recipients);
        $entityField = $route['entity_field'] ?? null;
        $entityId = $entityField === null ? null : $event->payload[$entityField] ?? null;
        if (! is_string($entityId) || $entityId === '') {
            return;
        }
        $dueAt = $this->audience->parentVisibilityDueAt(visibility: $route['visibility'], entityId: $entityId);
        if ($dueAt === null) {
            return;
        }
        foreach ($this->recipients->potentialParentIds(event: $event, route: $route) as $parentId) {
            if (isset($delivered[$parentId])) {
                continue;
            }
            $this->notifications->deferParentNotification(parentId: $parentId, schoolId: $event->schoolId, category: $category, payload: ['event_id' => $event->eventId, 'event_name' => $event->name], dueAt: $dueAt, visibility: $route['visibility'], entityId: $entityId);
        }
    }
}
