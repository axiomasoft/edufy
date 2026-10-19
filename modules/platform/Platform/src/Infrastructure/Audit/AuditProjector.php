<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Audit;

use Illuminate\Support\Facades\DB;

/** Projects one owner audit event into the platform schema. It never reads another service schema. */
final class AuditProjector
{
    public const CONSUMER = 'platform.audit.project';

    /** @param array<string, mixed> $payload */
    public function project(string $eventId, string $producer, string $action, ?string $scopeType, ?string $scopeId, array $payload, string $occurredAt): bool
    {
        return DB::transaction(function () use ($eventId, $producer, $action, $scopeType, $scopeId, $payload, $occurredAt): bool {
            $cursor = DB::table('audit_projection_cursor')->where('consumer_key', self::CONSUMER)->lockForUpdate()->first();
            $revision = ($cursor === null ? 0 : (int) $cursor->revision) + 1;
            $inserted = DB::table('audit_projection')->insertOrIgnore([[
                'event_id' => $eventId,
                'producer' => $producer,
                'revision' => $revision,
                'action' => $action,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'occurred_at' => $occurredAt,
                'projected_at' => now(),
            ]]);
            if ($inserted !== 1) {
                return false;
            }
            if ($cursor === null) {
                DB::table('audit_projection_cursor')->insert([
                    'consumer_key' => self::CONSUMER,
                    'revision' => $revision,
                    'cursor' => $eventId,
                ]);
            } else {
                DB::table('audit_projection_cursor')->where('consumer_key', self::CONSUMER)->update([
                    'revision' => $revision,
                    'cursor' => $eventId,
                ]);
            }

            return true;
        });
    }
}
