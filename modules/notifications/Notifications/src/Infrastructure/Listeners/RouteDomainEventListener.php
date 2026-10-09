<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Listeners;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Application\Ports\School\NotificationAudienceReader;
use Notifications\Application\Categories\TrustedNotificationProducer;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Edufy\Kernel\Events\EventEnvelopeData;

final readonly class RouteDomainEventListener
{
    public function __construct(
        private EventRoutingRegistry|false|null $routing = null,
        private ResolveRecipients|false|null $recipients = null,
        private NotificationBus|false|null $notifications = null,
        private NotificationAudienceReader|false|null $audience = null,
    ) {}

    public function handle(EventEnvelopeData $event): void
    {
        NotificationsAdmission::require('notifications.events.route');
        app(TrustedNotificationProducer::class)->forEvent(event: $event, operation: fn () => $this->route(event: $event));
    }

    private function route(EventEnvelopeData $event): void
    {
        $route = NotificationsAdmission::resolve($this->routing, \Notifications\Application\Routing\EventRoutingRegistry::class)->routeFor(eventName: $event->name);
        $category = NotificationCategory::tryFrom($route['category']) ?? new CategoryKey($route['category']);

        $recipients = NotificationsAdmission::resolve($this->recipients, \Notifications\Application\Routing\ResolveRecipients::class)->resolve(event: $event, route: $route);
        $payload = ['event_id' => $event->eventId, 'event_name' => $event->name];
        if ($event->name === 'contingent.promotion.applied'
            && ($event->payload['outcome'] ?? null) === 'promoted_conditionally'
            && is_string($event->payload['deadline_on'] ?? null)) {
            $payload['deadline_on'] = $event->payload['deadline_on'];
        }
        foreach ($recipients as $recipientId) {
            NotificationsAdmission::resolve($this->notifications, \Notifications\Contracts\NotificationBus::class)->notify(recipientId: $recipientId, category: $category, payload: $payload, schoolId: $event->schoolId);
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
        $dueAt = NotificationsAdmission::resolve($this->audience, \Notifications\Application\Ports\School\NotificationAudienceReader::class)->parentVisibilityDueAt(visibility: $route['visibility'], entityId: $entityId);
        if ($dueAt === null) {
            return;
        }
        foreach (NotificationsAdmission::resolve($this->recipients, \Notifications\Application\Routing\ResolveRecipients::class)->potentialParentIds(event: $event, route: $route) as $parentId) {
            if (isset($delivered[$parentId])) {
                continue;
            }
            NotificationsAdmission::resolve($this->notifications, \Notifications\Contracts\NotificationBus::class)->deferParentNotification(parentId: $parentId, schoolId: $event->schoolId, category: $category, payload: ['event_id' => $event->eventId, 'event_name' => $event->name], dueAt: $dueAt, visibility: $route['visibility'], entityId: $entityId);
        }
    }
}
