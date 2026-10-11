<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Audit;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Platform\Domain\Models\AuditLog;

final readonly class AuditRepository implements AuditPort
{
    public function __construct(private TenantContext $tenant) {}

    public function write(AuditRecord $record): AuditKey
    {
        TenantKey::assertColumn($this->tenant, $record->schoolId);

        if (! in_array($record->accessKind, ['read', 'write'], true)) {
            throw new InvalidArgumentException('Неизвестный вид доступа аудита.');
        }

        $created = ($record->createdAt ?? new DateTimeImmutable)->setTimezone(new DateTimeZone('UTC'));
        $row = DB::selectOne(query: 'INSERT INTO audit_log (actor_id, actor_role, panel, school_id, action, access_kind, object_type, object_id, scope_type, scope_id, payload, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::inet, ?) RETURNING id, created_at', bindings: [
            $record->actorId, $record->actorRole, $record->panel, $record->schoolId,
            $record->action, $record->accessKind, $record->objectType, $record->objectId,
            $record->scopeType, $record->scopeId,
            $record->payload === null ? null : json_encode($record->payload, JSON_THROW_ON_ERROR),
            $record->ip, $created->format('Y-m-d H:i:s.uP'),
        ]);

        if (! is_object($row)) {
            throw new LogicException('Audit insert did not return a row.');
        }
        $id = $row->id ?? null;
        $createdAt = $row->created_at ?? null;
        if ((! is_int($id) && (! is_string($id) || ! ctype_digit($id))) || ! is_string($createdAt)) {
            throw new LogicException('Audit insert returned an invalid key.');
        }

        return new AuditKey(id: (int) $id, createdAt: new DateTimeImmutable($createdAt));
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
        $row = AuditLog::query()->where('id', $key->id)->where('created_at', $key->createdAt->format('Y-m-d H:i:s.uP'))->first();

        if ($row === null) {
            return null;
        }

        return new AuditRecord(action: $row->action, actorId: $row->actor_id, actorRole: $row->actor_role,
            panel: $row->panel, schoolId: $row->school_id, accessKind: $row->access_kind,
            objectType: $row->object_type, objectId: $row->object_id, scopeType: $row->scope_type,
            scopeId: $row->scope_id, payload: $row->payload, ip: $row->ip, createdAt: $row->created_at->toDateTimeImmutable());
    }
}
