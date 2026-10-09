<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Commerce\BalanceCheckpointData;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use DateTimeInterface;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Collection;

/** A2.5: commerce capability is not available in the school service until pending:C4.1; every call throws before any SQL/IO. */
final class CommerceCreditLedgerQuery implements CreditLedgerQuery
{
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): Collection
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.entriesFor', 'commerce', 'pending:C4.1');
    }

    public function balanceAt(string $accountId, int $seq): ?string
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.balanceAt', 'commerce', 'pending:C4.1');
    }

    public function lastCheckpoint(string $accountId): ?BalanceCheckpointData
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.lastCheckpoint', 'commerce', 'pending:C4.1');
    }

    public function entriesAfterCheckpoint(string $accountId, ?BalanceCheckpointData $checkpoint = null): Collection
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.entriesAfterCheckpoint', 'commerce', 'pending:C4.1');
    }

    public function tailEntryCount(string $accountId, ?BalanceCheckpointData $checkpoint = null): int
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.tailEntryCount', 'commerce', 'pending:C4.1');
    }

    public function consumeEntryId(string $referenceType, string $referenceId): ?string
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.consumeEntryId', 'commerce', 'pending:C4.1');
    }

    public function chunkConsumeEntriesByReferenceType(string $referenceType, int $size, callable $callback): void
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.chunkConsumeEntriesByReferenceType', 'commerce', 'pending:C4.1');
    }

    public function schoolHolderId(string $accountId): ?string
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.schoolHolderId', 'commerce', 'pending:C4.1');
    }
}
