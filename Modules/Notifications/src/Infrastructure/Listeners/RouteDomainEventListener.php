<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Listeners;

use Journal\Contracts\NotificationAudienceReader;
use Notifications\Application\Categories\TrustedNotificationProducer;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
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
        app(TrustedNotificationProducer::class)->forEvent(event: $event, operation: fn () => $this->route(event: $event));
    }

    private function route(EventEnvelopeData $event): void
    {
        $route = $this->routing->routeFor(eventName: $event->name);
        $category = NotificationCategory::tryFrom($route['category']) ?? new CategoryKey($route['category']);

        $recipients = $this->recipients->resolve(event: $event, route: $route);
        $payload = ['event_id' => $event->eventId, 'event_name' => $event->name];
        if ($event->name === 'contingent.promotion.applied'
            && ($event->payload['outcome'] ?? null) === 'promoted_conditionally'
            && is_string($event->payload['deadline_on'] ?? null)) {
            $payload['deadline_on'] = $event->payload['deadline_on'];
        }
        foreach ($recipients as $recipientId) {
            $this->notifications->notify(recipientId: $recipientId, category: $category, payload: $payload, schoolId: $event->schoolId);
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
