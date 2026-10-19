<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

final class InMemoryIdempotencyRegistry implements IdempotencyRegistry
{
    /** @var array<string, StoredOutcome> */
    private array $records = [];

    public function find(string $caller, string $operationId): ?StoredOutcome
    {
        return $this->records[$caller."\0".$operationId] ?? null;
    }

    public function remember(string $caller, string $operationId, StoredOutcome $outcome, int $retentionDays): void
    {
        $this->records[$caller."\0".$operationId] ??= $outcome;
    }
}
