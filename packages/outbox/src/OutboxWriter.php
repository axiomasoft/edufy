<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Events\NotDurable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Writes one outbox row on the caller's connection, inside the caller's transaction. */
final readonly class OutboxWriter
{
    public function __construct(
        private EventRegistry $registry,
        private TenantContext $tenant,
        private string $table = 'carrier_outbox',
        private bool $schoolColumn = false,
    ) {}

    public function append(DomainEvent $event): void
    {
        if (DB::connection()->transactionLevel() < 1 || $event instanceof NotDurable) {
            throw new LogicException('Outbox требует транзакцию доменной записи и свершившийся факт.');
        }
        if (($this->registry->definition(name: $event::name(), version: $event->schemaVersion)['scope'] ?? 'school') === 'platform') {
            if ($event->schoolId !== null) {
                throw new LogicException('Platform-событие не несёт school_id.');
            }
        } else {
            TenantKey::assertColumn($this->tenant, $event->schoolId);
        }
        $payload = $this->registry->validate($event);
        $row = [
            'id' => $event->eventId,
            'name' => $event::name(),
            'schema_version' => $event->schemaVersion,
            'owner_module' => explode('.', $event::name(), 2)[0],
            'actor_type' => $event->actor['type'],
            'actor_id' => $event->actor['id'],
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'occurred_at' => $event->occurredAt,
            'next_attempt_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if ($this->schoolColumn) {
            $row['school_id'] = $event->schoolId;
        } else {
            $row += CarrierScope::columns($this->tenant->key());
        }
        DB::table($this->table)->insert($row);
    }
}
