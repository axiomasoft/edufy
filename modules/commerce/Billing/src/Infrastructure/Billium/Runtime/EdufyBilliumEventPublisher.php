<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Runtime;

use Billium\Core\Contracts\Runtime\EventPublisher;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Ramsey\Uuid\Uuid;

final readonly class EdufyBilliumEventPublisher implements EventPublisher
{
    private const EVENTS = [
        'invoice.issued.v1' => 'billing.invoice.issued',
        'credit_note.issued.v1' => 'billing.credit_note.issued',
        'payment.outcome.v1' => 'billing.payment.outcome',
        'allocation.applied.v1' => 'billing.allocation.applied',
        'discrepancy.recorded.v1' => 'billing.discrepancy.recorded',
    ];

    public function __construct(private DatabaseManager $databases, private TenantContext $tenant) {}

    public static function destinations(): \Billium\Platform\Data\EventContracts\PublicEventDestinations
    {
        $routes = [];
        foreach (array_keys(self::EVENTS) as $type) {
            $routes['events-2026-10-v1|billium.event.v1|'.$type] = ['carrier_outbox'];
        }
        return new \Billium\Platform\Data\EventContracts\PublicEventDestinations($routes);
    }

    public function publish(string $destinationRef, array $message): void
    {
        $name = self::EVENTS[$message['eventType'] ?? ''] ?? throw new LogicException('Unsupported Billium event for carrier_outbox');
        $eventId = $message['eventId'];
        if (!is_string($eventId) || $eventId === '' || $destinationRef !== 'carrier_outbox') {
            throw new LogicException('Invalid Billium event identity or destination');
        }
        $id = Uuid::isValid($eventId) ? $eventId : Uuid::uuid5(Uuid::NAMESPACE_URL, 'urn:edufy:billium:event:'.$eventId)->toString();
        $seller = $message['sellerRef'];
        if ($seller === config('edufy-billing-host.default_seller_ref')) {
            $key = TenantKey::platform();
        } elseif (preg_match('/\Aseller:(school|ministry):(.+)\z/', $seller, $m)) {
            $key = new TenantKey($m[1], $m[2]);
        } else {
            throw new LogicException('Unsupported Billium event seller');
        }
        $db = $this->databases->connection(config('billium.connection'));
        if ($db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new LogicException('Billium transport requires Tx0');
        }
        $now = now();
        $this->tenant->runFor($key, static function () use ($db, $key, $id, $name, $message, $now): void {
            $scope = CarrierScope::columns($key);
            $payload = json_encode($message, JSON_THROW_ON_ERROR);
            $stored = $db->table('carrier_outbox')->insertOrIgnore($scope + [
                'id' => $id, 'name' => $name, 'schema_version' => 1, 'owner_module' => 'billing',
                'actor_type' => 'system', 'actor_id' => null, 'payload' => $payload,
                'occurred_at' => $message['occurredAt'], 'created_at' => $now, 'updated_at' => $now, 'next_attempt_at' => $now,
            ]);
            if ($stored === 0 && !$db->table('carrier_outbox')->where($scope)->where('id', $id)
                ->where('owner_module', 'billing')->where('name', $name)->whereRaw('payload = ?::jsonb', [$payload])->exists()) {
                throw new LogicException('Billium event ID conflicts with an existing carrier message');
            }
        });
    }
}
