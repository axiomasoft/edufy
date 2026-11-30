<?php

declare(strict_types=1);

namespace Notifications\Application\Consumers;

use Edufy\Kernel\Events\EventEnvelopeData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Application\Routing\ResolveRecipients;
use Ramsey\Uuid\Uuid;

final readonly class CommerceRealtimeAlertConsumer
{
    public const VERSIONS = [
        'billing.balance.low' => 2,
        'billing.burn.threshold' => 2,
        'billing.invoice.issued' => 1,
        'billing.overage.billed' => 1,
        'commerce.order.paid' => 1,
        'commerce.subscription.changed' => 1,
    ];

    public function __construct(private EventRoutingRegistry $routes, private ResolveRecipients $recipients) {}

    public function record(EventEnvelopeData $event): void
    {
        if ((self::VERSIONS[$event->name] ?? null) !== $event->schemaVersion) {
            return;
        }

        $route = $this->routes->routeFor($event->name);
        $recipientIds = $this->recipientIds($event, $route);
        $entity = $event->payload[$route['entity_field']] ?? null;
        $reference = is_string($entity) && Str::isUuid($entity) ? $entity : $event->eventId;
        $alert = json_encode(['event_name' => $event->name, 'entity_ref' => $reference], JSON_THROW_ON_ERROR);
        $tenantKey = $event->schoolId === null ? 'platform:installation' : 'school:'.strtolower($event->schoolId);
        $namespace = Uuid::isValid($event->eventId)
            ? Uuid::fromString($event->eventId)
            : Uuid::uuid5(Uuid::NAMESPACE_URL, 'urn:edufy:event:'.$event->eventId);

        DB::transaction(static function () use ($recipientIds, $event, $route, $alert, $tenantKey, $namespace): void {
            foreach ($recipientIds as $recipientId) {
                DB::table('ntf_realtime_delivery_intents')->insertOrIgnore([
                    'id' => Uuid::uuid5($namespace, $recipientId)->toString(),
                    'source_event_id' => $event->eventId,
                    'recipient_id' => $recipientId,
                    'tenant_key' => $tenantKey,
                    'category' => $route['category'],
                    'payload' => $alert,
                    'next_attempt_at' => now(),
                ]);
            }
        });
    }

    /** @return list<string> */
    private function recipientIds(EventEnvelopeData $event, array $route): array
    {
        if ($route['audience'] === 'customer') {
            $ref = $event->payload['customer_ref'] ?? null;
            $customer = is_string($ref) && preg_match('/\Acustomer:user:(.+)\z/', $ref, $match) === 1 ? $match[1] : '';
            $ids = Str::isUuid($customer) ? [$customer] : [];
        } else {
            $ids = $this->recipients->resolve($event, $route);
        }
        $recipients = array_values(array_unique(array_map(strtolower(...), array_filter($ids, Str::isUuid(...)))));
        if ($route['audience'] === 'billing' && $recipients === []) {
            throw new LogicException('Billing event requires an explicit recipient account.');
        }

        return $recipients;
    }
}
