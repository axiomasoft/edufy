<?php

declare(strict_types=1);

namespace Platform\Database\Factories;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Domain\Models\AuditLog;

/** @extends Factory<AuditLog> */
final class AuditLogFactory extends Factory
{
    protected $model = AuditLog::class;

    public function definition(): array
    {
        return ['action' => 'fixture.created', 'actor_id' => null, 'actor_role' => 'system', 'panel' => 'job', 'school_id' => null, 'access_kind' => 'write', 'object_type' => null, 'object_id' => null, 'scope_type' => null, 'scope_id' => null, 'payload' => ['fixture' => true], 'ip' => '127.0.0.1', 'created_at' => new DateTimeImmutable];
    }

    protected function store(Collection $results)
    {
        foreach ($results as $model) {
            $key = app(AuditPort::class)->write(new AuditRecord(action: $model->action, actorId: $model->actor_id, actorRole: $model->actor_role, panel: $model->panel, schoolId: $model->school_id, accessKind: $model->access_kind, objectType: $model->object_type, objectId: $model->object_id, scopeType: $model->scope_type, scopeId: $model->scope_id, payload: $model->payload, ip: $model->ip, createdAt: $model->created_at->toDateTimeImmutable()));
            $model->setAttribute(key: 'id', value: $key->id);
            $model->setAttribute(key: 'created_at', value: $key->createdAt);
            $model->syncOriginal();
            $model->exists = true;
            $model->wasRecentlyCreated = true;
        }
    }
}
