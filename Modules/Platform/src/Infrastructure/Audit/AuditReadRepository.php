<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Audit;

use Platform\Contracts\AuditKey;
use Platform\Contracts\AuditReadFeed;
use Platform\Contracts\AuditRecord;
use Platform\Domain\Models\AuditLog;

final readonly class AuditReadRepository implements AuditReadFeed
{
    public function forAction(string $action): array
    {
        $result = [];
        foreach (AuditLog::query()->where('action', $action)->where('access_kind', 'read')->get() as $row) {
            $result[] = ['key' => new AuditKey(id: $row->id, createdAt: $row->created_at->toDateTimeImmutable()),
                'record' => new AuditRecord(action: $row->action, actorId: $row->actor_id, actorRole: $row->actor_role,
                    panel: $row->panel, schoolId: $row->school_id, accessKind: $row->access_kind,
                    objectType: $row->object_type, objectId: $row->object_id, scopeType: $row->scope_type,
                    scopeId: $row->scope_id, payload: $row->payload, createdAt: $row->created_at->toDateTimeImmutable())];
        }

        return $result;
    }
}
