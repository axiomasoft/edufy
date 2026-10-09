<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

/**
 * Owner command registry, unique by (caller_service, operation_id). The production implementation must commit the record
 * atomically with the local effect/audit/outbox (DB table lands with the first real endpoint, B1.1+; decision A5.1-4).
 */
interface IdempotencyRegistry
{
    public function find(string $caller, string $operationId): ?StoredOutcome;

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void;
}
