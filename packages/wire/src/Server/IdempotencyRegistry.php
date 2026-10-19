<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

/**
 * Owner command registry, unique by (caller_service, operation_id). The production implementation must commit the record
 * atomically with the local effect/audit/outbox using the same guarded owner connection.
 */
interface IdempotencyRegistry
{
    public function find(string $caller, string $operationId): ?StoredOutcome;

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void;
}
