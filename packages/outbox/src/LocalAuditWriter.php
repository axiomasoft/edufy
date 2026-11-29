<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Owner-local audit on carrier_audit. Retention and erasure stay with the platform audit table. */
final readonly class LocalAuditWriter implements AuditPort
{
    /** @param array<string, class-string<DomainEvent>> $eventsByAction Owner-declared, registered audit publications. */
    public function __construct(private TenantContext $tenant, private array $eventsByAction = []) {}

    public function write(AuditRecord $record): AuditKey
    {
        TenantKey::assertColumn($this->tenant, $record->schoolId);
        if (! in_array($record->accessKind, ['read', 'write'], true)) {
            throw new InvalidArgumentException('Неизвестный вид доступа аудита.');
        }
        $created = ($record->createdAt ?? new DateTimeImmutable)->setTimezone(new DateTimeZone('UTC'));
        $row = DB::selectOne(
            'INSERT INTO carrier_audit (actor_id, actor_role, panel, school_id, action, access_kind, object_type, object_id, scope_type, scope_id, payload, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::inet, ?) RETURNING id, created_at',
            [
                $record->actorId, $record->actorRole, $record->panel, $record->schoolId,
                $record->action, $record->accessKind, $record->objectType, $record->objectId,
                $record->scopeType, $record->scopeId,
                $record->payload === null ? null : json_encode($record->payload, JSON_THROW_ON_ERROR),
                $record->ip, $created->format('Y-m-d H:i:s.uP'),
            ],
        );
        if (! is_object($row) || ! isset($row->id, $row->created_at)) {
            throw new LogicException('Audit insert did not return a row.');
        }
        $key = new AuditKey(id: (int) $row->id, createdAt: new DateTimeImmutable((string) $row->created_at));
        if (DB::connection()->transactionLevel() > 0) {
            $actor = ['type' => $record->actorId === null ? 'system' : 'user', 'id' => $record->actorId];
            $payload = [
                'audit_id' => $key->id,
                'action' => $record->action,
                'scope_type' => $record->scopeType,
                'scope_id' => $record->scopeId,
            ];
            $eventClass = $this->eventsByAction[$record->action] ?? null;
            if ($eventClass !== null) {
                app(OutboxWriter::class)->append(new $eventClass(
                    $this->tenant, app(EventRegistry::class), $payload, actor: $actor, occurredAt: $created,
                ));

                return $key;
            }
            $eventId = (string) Str::uuid7();
            DB::table('carrier_outbox')->insert(CarrierScope::columns($this->tenant->key()) + [
                'id' => $eventId,
                'name' => 'owner.audit.recorded',
                'schema_version' => 1,
                'owner_module' => 'owner',
                'actor_type' => $actor['type'],
                'actor_id' => $record->actorId,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'occurred_at' => $created,
                'next_attempt_at' => $created,
                'created_at' => $created,
                'updated_at' => $created,
            ]);
        }

        return $key;
    }

    public function sensitiveRead(AuditRecord $record, callable $read): mixed
    {
        if ($record->accessKind !== 'read' || $record->actorId === null || $record->actorRole === null || $record->panel === null
            || ($record->objectType === null && $record->scopeType === null)) {
            throw new InvalidArgumentException('Sensitive-PII требует read-событие с актором, ролью, панелью и поверхностью.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Sensitive-read требует durable audit до чтения; внешняя транзакция запрещена.');
        }
        $this->write($record);

        return $read();
    }

    public function find(AuditKey $key): ?AuditRecord
    {
        $query = DB::table('carrier_audit')->where('id', $key->id)->where('created_at', $key->createdAt->format('Y-m-d H:i:s.uP'));
        $school = $this->tenant->key()->storedId();
        if ($school !== null) {
            $query->where('school_id', $school);
        }
        $row = $query->first();
        if ($row === null) {
            return null;
        }
        $payload = $row->payload;
        if (is_string($payload)) {
            $payload = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        }

        return new AuditRecord(
            action: (string) $row->action,
            actorId: $row->actor_id,
            actorRole: $row->actor_role,
            panel: $row->panel,
            schoolId: $row->school_id,
            accessKind: (string) $row->access_kind,
            objectType: $row->object_type,
            objectId: $row->object_id,
            scopeType: $row->scope_type,
            scopeId: $row->scope_id,
            payload: is_array($payload) ? $payload : null,
            ip: $row->ip,
            createdAt: new DateTimeImmutable((string) $row->created_at),
        );
    }
}
