<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Outbox;

use Marketplace\Infrastructure\Commerz\SchoolPortalChannelOwner;
use Commerz\Outbox\Data\IntegrationEvent;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

final class SubscriptionEventPublisher
{
    public function consume(IntegrationEvent $event): void
    {
        $kind = match ($event->type) {
            'subscriptions.contract_created', 'subscriptions.contract_resumed' => 'activated',
            'subscriptions.cycle_billed' => $event->payload['next_billing_at'] === null ? 'expired' : 'renewed',
            'subscriptions.contract_paused' => 'paused',
            'subscriptions.contract_canceled' => 'cancelled',
            'subscriptions.contract_expired' => 'expired',
            default => null,
        };
        if ($kind === null) {
            return;
        }
        $id = $event->payload['contract_id'];
        $contract = DB::table('cmz_subscription_contracts')->where('id', $id)->sole();
        $order = $event->payload['order_ref'] ?? $contract->origin_order_ref;
        $this->changed($event->eventId, $kind, $id, $order, $contract->customer_ref, $event->occurredAt, $contract->channel_id);
    }

    public function changed(string $key, string $kind, string $subscription, ?string $order, string $customer, DateTimeImmutable $at, string $channel): void
    {
        $this->publish('commerce.subscription.changed', $key, [
            'subscription_ref' => $subscription, 'order_ref' => $order, 'customer_ref' => $customer,
            'change_kind' => $kind, 'effective_at' => $at->format(DATE_ATOM),
        ], $at, $channel);
    }

    public function publish(string $name, string $key, array $payload, DateTimeImmutable $at, string $channel): void
    {
        $school = SchoolPortalChannelOwner::forChannel($channel);
        $scope = $school === null ? TenantKey::platform() : new TenantKey('school', $school);
        DB::table('carrier_outbox')->insertOrIgnore(CarrierScope::columns($scope) + [
            'id' => Uuid::uuid5(Uuid::NAMESPACE_URL, $name.'/'.$key)->toString(),
            'owner_module' => 'Marketplace', 'name' => $name, 'schema_version' => 1, 'actor_type' => 'system',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'occurred_at' => $at->format('Y-m-d H:i:s.uP'),
            'created_at' => now(), 'updated_at' => now(), 'next_attempt_at' => now(),
        ]);
    }
}
