<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Throwable;

final class RetryableAtomicIdempotencyRegistry implements AtomicIdempotencyRegistry
{
    public function __construct(
        private readonly AtomicIdempotencyRegistry $inner,
    ) {}

    public function find(string $caller, string $operationId): ?StoredOutcome
    {
        return $this->inner->find($caller, $operationId);
    }

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
    {
        $this->inner->remember($caller, $operationId, $outcome, $retentionDays);
    }

    public function runCommand(string $caller, string $operationId, callable $operation): WireResponse
    {
        for ($attempt = 1; true; $attempt++) {
            try {
                return $this->inner->runCommand($caller, $operationId, $operation);
            } catch (Throwable $e) {
                $retryable = RetryableTransactionException::fromThrowable($e);
                if ($retryable === null) {
                    throw $e;
                }
                if ($attempt === 3) {
                    throw $retryable;
                }
                usleep(random_int(12_500, 37_500));
            }
        }
    }
}
