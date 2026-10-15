<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

use DateTimeInterface;
use Illuminate\Support\Collection;

/** Local consumer copy of Billing/Contracts/CreditLedgerQuery (owner: commerce); disposition pending:C4.2 (A2.4; consumer wiring re-pointed from closed C4.1). */
interface CreditLedgerQuery
{
    /** @return Collection<int, CreditEntryData> */
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): Collection;

    public function balanceAt(string $accountId, int $seq): ?string;

    public function lastCheckpoint(string $accountId): ?BalanceCheckpointData;

    /** @return Collection<int, CreditEntryData> */
    public function entriesAfterCheckpoint(string $accountId, ?BalanceCheckpointData $checkpoint = null): Collection;

    public function tailEntryCount(string $accountId, ?BalanceCheckpointData $checkpoint = null): int;

    public function consumeEntryId(string $referenceType, string $referenceId): ?string;

    /**
     * @param  callable(list<CreditEntryData>): void  $callback
     */
    public function chunkConsumeEntriesByReferenceType(string $referenceType, int $size, callable $callback): void;

    public function schoolHolderId(string $accountId): ?string;
}
