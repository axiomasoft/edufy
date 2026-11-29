<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Closure;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Events\NotDurable;
use Edufy\Kernel\Events\RevisionedEvent;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Writes one outbox row on the caller's connection, inside the caller's transaction. */
final readonly class OutboxWriter
{
    /** @param (Closure(): ?string)|null $traceparentProvider */
    public function __construct(
        private EventRegistry $registry,
        private TenantContext $tenant,
        private string $table = 'carrier_outbox',
        private bool $schoolColumn = false,
        private ?Closure $traceparentProvider = null,
    ) {}

    public function append(DomainEvent $event): void
    {
        if (DB::connection()->transactionLevel() < 1 || $event instanceof NotDurable) {
            throw new LogicException('Outbox требует транзакцию доменной записи и свершившийся факт.');
        }
        $platform = $event->platformScoped;
        if ($platform && $event->schoolId !== null) {
            throw new LogicException('Platform-событие не несёт school_id.');
        }
        if (! $platform) {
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
        if ($event instanceof RevisionedEvent) {
            $id = $event->aggregateId();
            $revision = $event->aggregateRevision();
            if ($id === '' || $revision < 1) {
                throw new LogicException('Revisioned event requires an aggregate and positive owner revision.');
            }
            $row += ['aggregate_id' => $id, 'aggregate_revision' => $revision];
        }
        if ($this->schoolColumn) {
            $row['school_id'] = $event->schoolId;
        } else {
            $row += CarrierScope::columns($this->tenant->key());
        }
        if ($this->table === 'carrier_outbox' && $this->traceparentProvider !== null) {
            $traceparent = self::validTraceparent(($this->traceparentProvider)());
            if ($traceparent !== null) {
                $row['traceparent'] = $traceparent;
            }
        }
        // A registry-declared platform event is a platform row: it is written in an explicit platform context, so
        // the SQL tenant guard checks it as such instead of being loosened for a school/person caller.
        $platform
            ? $this->tenant->runFor(TenantKey::platform(), fn () => DB::table($this->table)->insert($row))
            : DB::table($this->table)->insert($row);
    }

    public static function validTraceparent(mixed $traceparent): ?string
    {
        if (! is_string($traceparent) || preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/D', $traceparent, $parts) !== 1
            || $parts[1] === str_repeat('0', 32) || $parts[2] === str_repeat('0', 16)) {
            return null;
        }

        return $traceparent;
    }
}
