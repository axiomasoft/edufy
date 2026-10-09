<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\Cancellable;
use Platform\Domain\Models\DomainEventOutbox;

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
        DomainEventOutbox::query()->create([
            'id' => $event->eventId, 'name' => $event::name(), 'schema_version' => $event->schemaVersion,
            'owner_module' => explode('.', $event::name())[0], 'school_id' => $event->schoolId,
            'actor_type' => $event->actor['type'], 'actor_id' => $event->actor['id'],
            'payload' => $payload, 'occurred_at' => $event->occurredAt, 'next_attempt_at' => now(),
        ]);
        // Durable intent уже записан. Scheduler пробуждает relay независимо от процесса эмитента;
        // relay ставит jobs с afterCommit, ни одна доставка не запускается из этой транзакции.
    }
}
