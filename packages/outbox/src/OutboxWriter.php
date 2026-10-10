<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\Cancellable;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Owner-local outbox writer (B1.1, moved from the Platform module, Infrastructure/Outbox): the event row is written on the owner's
 * own connection inside the business transaction, so business commit and outbox are atomic (a rollback removes both).
 */
final readonly class OutboxWriter
{
    public function __construct(private EventRegistry $registry, private TenantContext $tenant) {}

    public function append(DomainEvent $event): void
    {
        if (DB::connection()->transactionLevel() < 1 || $event instanceof Cancellable) {
            throw new LogicException('Outbox требует транзакцию доменной записи и свершившийся факт.');
        }
        $this->tenant->assertSchool($event->schoolId);
        $payload = $this->registry->validate($event);
        $now = now();
        DB::table('domain_event_outbox')->insert([
            'id' => $event->eventId, 'name' => $event::name(), 'schema_version' => $event->schemaVersion,
            'owner_module' => explode('.', $event::name())[0], 'school_id' => $event->schoolId,
            'actor_type' => $event->actor['type'], 'actor_id' => $event->actor['id'],
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'occurred_at' => $event->occurredAt,
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        // Durable intent is written. The relay is woken after commit (queued, never synchronous) and by the
        // scheduler independently of the emitter process; no delivery starts inside this transaction.
        if (config('queue.default') !== 'sync') {
            DB::afterCommit(static fn () => RelayOutboxJob::dispatch());
        }
    }
}
