<?php

declare(strict_types=1);

namespace App\Actions\Audit;

use App\Models\Audit\AuditLog;

/**
 * Пишет одну запись в журнал значимых действий (ФЗ-152). Append-only.
 *
 * payload намеренно принимает только обезличенные метаданные — сырой ПД сюда попадать
 * не должен, потому что журнал переживает right-to-erasure (retention ≥3 года).
 */
final readonly class WriteAuditLogAction
{
    /**
     * @param  array<string, scalar|null>  $payload  обезличенные метаданные действия
     */
    public function handle(
        ?string $actorId,
        string $action,
        string $objectType,
        string $objectId,
        array $payload,
        ?string $ip,
    ): AuditLog {
        return AuditLog::create([
            'actor_id' => $actorId,
            'action' => $action,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'payload' => $payload,
            'ip' => $ip,
        ]);
    }
}
