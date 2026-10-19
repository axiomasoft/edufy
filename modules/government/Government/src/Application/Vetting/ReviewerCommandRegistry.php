<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use Closure;
use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\StoredOutcome;
use Edufy\Wire\Server\WireResponse;
use Government\Domain\Models\VettingCommand;
use Illuminate\Support\Facades\DB;

/** Preparation/observation surrounds the registry; only local effects enter its transaction. */
final readonly class ReviewerCommandRegistry implements AtomicIdempotencyRegistry
{
    private PostgresIdempotencyRegistry $registry;

    public function __construct(private ?Closure $around = null)
    {
        $this->registry = new PostgresIdempotencyRegistry(
            query: static function (string $sql, array $bindings): array {
                $rows = DB::select($sql, $bindings);
                app(VettingOwnerReads::class)->checkpoint();

                return $rows;
            },
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => ReviewerPreparation::bounded(function () use ($operation) {
                $result = $operation();
                app(VettingOwnerReads::class)->checkpoint();

                return $result;
            }),
            table: (new VettingCommand)->getTable(), owner: 'government');
    }

    public function runCommand(string $caller, string $operationId, callable $operation): WireResponse
    {
        $run = fn () => $this->registry->runCommand($caller, strtolower($operationId), $operation);

        return $this->around === null ? $run() : ($this->around)($run);
    }

    public function find(string $caller, string $operationId): ?StoredOutcome
    {
        return $this->registry->find($caller, strtolower($operationId));
    }

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
    {
        // Unavailable/unknown results roll back all local effects and are never retained as terminal.
        if ($outcome->status < 500) {
            $this->registry->remember($caller, strtolower($operationId), $outcome, max(30, $retentionDays));
        }
    }
}
