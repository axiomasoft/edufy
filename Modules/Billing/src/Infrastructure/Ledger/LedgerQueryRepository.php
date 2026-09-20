<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Ledger;

use Billing\Contracts\BalanceCheckpointData;
use Billing\Contracts\CreditEntryData;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditEntry;
use DateTimeInterface;
use Illuminate\Support\Collection;

final readonly class LedgerQueryRepository implements CreditLedgerQuery
{
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): Collection
    {
        $query = CreditEntry::query()
            ->where('account_id', $accountId)
            ->orderBy('seq');

        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('created_at', '<=', $to);
        }

        return $query->get()->map(static fn (CreditEntry $entry): CreditEntryData => $entry->toData());
    }

    public function balanceAt(string $accountId, int $seq): ?string
    {
        if ($seq < 1) {
            return null;
        }

        $entry = CreditEntry::query()
            ->where('account_id', $accountId)
            ->where('seq', $seq)
            ->first();

        return $entry === null ? null : (string) $entry->balance_after;
    }

    public function lastCheckpoint(string $accountId): ?BalanceCheckpointData
    {
        $checkpoint = BalanceCheckpoint::query()
            ->where('account_id', $accountId)
            ->orderByDesc('last_seq')
            ->first();

        return $checkpoint?->toData();
    }

    public function entriesAfterCheckpoint(string $accountId, ?BalanceCheckpointData $checkpoint = null): Collection
    {
        $query = CreditEntry::query()
            ->where('account_id', $accountId)
            ->orderBy('seq');

        if ($checkpoint !== null) {
            $query->where('seq', '>', $checkpoint->lastSeq);
        }

        return $query->get()->map(static fn (CreditEntry $entry): CreditEntryData => $entry->toData());
    }

    public function tailEntryCount(string $accountId, ?BalanceCheckpointData $checkpoint = null): int
    {
        $query = CreditEntry::query()->where('account_id', $accountId);
        if ($checkpoint !== null) {
            $query->where('seq', '>', $checkpoint->lastSeq);
        }

        return $query->count();
    }
}
