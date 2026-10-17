<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\StoredOutcome;
use Edufy\Wire\Server\WireResponse;
use Government\Domain\Models\VettingCommand;
use Illuminate\Support\Facades\DB;

/** Owner-local registry. The unavailable approval child (501) is not a retained terminal result. */
final readonly class ReviewerCommandRegistry implements AtomicIdempotencyRegistry
{
    private PostgresIdempotencyRegistry $registry;

    public function __construct()
    {
        $this->registry = new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => ReviewerPreparation::bounded($operation),
            table: (new VettingCommand)->getTable(), owner: 'government');
    }

    public function runCommand(string $caller, string $operationId, callable $operation): WireResponse
    {
        return $this->registry->runCommand($caller, strtolower($operationId), $operation);
    }

    public function find(string $caller, string $operationId): ?StoredOutcome
    {
        return $this->registry->find($caller, strtolower($operationId));
    }

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
    {
        // WireKernel also offers nonretryable 501 to remember(). It must reach runCommand's 5xx rollback,
        // never a terminal INSERT or a fabricated successful approval. All local changes still roll back.
        if ($outcome->status < 500) {
            $this->registry->remember($caller, strtolower($operationId), $outcome, $retentionDays);
        }
    }
}
