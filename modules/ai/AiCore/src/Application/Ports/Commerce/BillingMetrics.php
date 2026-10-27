<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Reports a confirmed repair fact through AI's transactional outbox, never a money command. */
interface BillingMetrics
{
    public function recordBijectionRepair(string $operationId, string $kind, string $accountId, string $taskId, string $entryId): void;
}
