<?php

declare(strict_types=1);

namespace Files\Application\Ports\Platform;

/**
 * Prepared custody access for privacy.att_retention_days; never deletion or completion authority.
 * Persist the exact school, intent UUID and immutable batch digest before acquire; reuse all three on retry.
 * Unknown outcomes retain custody. Acquire may replay stale state; read inspects the current record.
 */
interface PolicyIntents
{
    /**
     * @return array{intent_operation_id: string, school_id: string, caller_service: string, policy_key: string, batch_hash: string, retention_days: int, status: string, completion_receipt_hash: ?string}
     */
    public function acquire(string $schoolId, string $intentOperationId, string $batchHash): array;

    /**
     * @return array{intent_operation_id: string, school_id: string, caller_service: string, policy_key: string, batch_hash: string, retention_days: int, status: string, completion_receipt_hash: ?string}
     */
    public function read(string $schoolId, string $intentOperationId, string $batchHash): array;
}
