<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Listeners;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Outbox\DeferredIntent;
use Notifications\Application\Categories\EmitterOwnership;
use Notifications\Application\Categories\TrustedNotificationProducer;
use Notifications\Application\Crisis\RecordCrisisInbox;
use Notifications\Application\Crisis\RecordManualCrisisInbox;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

final readonly class RouteDomainEventListener
{
    public function __construct(
        private EventRoutingRegistry|false|null $routing = null,
        private ResolveRecipients|false|null $recipients = null,
        private NotificationBus|false|null $notifications = null,
    ) {}

    public function handle(EventEnvelopeData $event): ?DeferredIntent
    {
        if ($event->name === 'aicore.crisis.detected') {
            app(EmitterOwnership::class)->assertEvent($event, 'crisis');

            return app(RecordCrisisInbox::class)->intent(event: $event);
        }
        if ($event->name === RecordManualCrisisInbox::EVENT) {
            app(EmitterOwnership::class)->assertEvent($event, RecordManualCrisisInbox::CATEGORY);

            return app(RecordManualCrisisInbox::class)->intent($event);
        }
        NotificationsAdmission::require('notifications.events.route');
        app(TrustedNotificationProducer::class)->forEvent(event: $event, operation: fn () => $this->route(event: $event));

        return null;
    }

    private function route(EventEnvelopeData $event): void
    {
        $route = NotificationsAdmission::resolve($this->routing, EventRoutingRegistry::class)->routeFor(eventName: $event->name);
        app(EmitterOwnership::class)->assertEvent($event, $route['category']);
        $category = NotificationCategory::tryFrom($route['category']) ?? new CategoryKey($route['category']);
        $recipients = NotificationsAdmission::resolve($this->recipients, ResolveRecipients::class)->resolve(event: $event, route: $route);
        if ($recipients === []) {
            return;
        }
        $payload = ['event_id' => $event->eventId, 'event_name' => $event->name];
        if ($event->name === 'contingent.promotion.applied'
            && ($event->payload['outcome'] ?? null) === 'promoted_conditionally'
            && is_string($event->payload['deadline_on'] ?? null)) {
            $payload['deadline_on'] = $event->payload['deadline_on'];
        }
        foreach ($recipients as $recipientId) {
            NotificationsAdmission::resolve($this->notifications, NotificationBus::class)->notify(
                recipientId: $recipientId,
                category: $category,
                payload: $payload,
                schoolId: $event->schoolId,
            );
        }
    }
}
