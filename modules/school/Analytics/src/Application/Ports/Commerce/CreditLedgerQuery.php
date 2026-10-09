<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Commerce;

use DateTimeInterface;
use Illuminate\Support\Collection;

/** Local consumer copy of Billing/Contracts/CreditLedgerQuery (owner: commerce); disposition pending:C4.1 (A2.5). */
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
