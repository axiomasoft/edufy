<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Ledger;

use Billing\Contracts\BalanceCheckpointData;
use Billing\Contracts\CreditEntryData;
use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use DateTimeInterface;
use Illuminate\Support\Collection;

final readonly class LedgerQueryRepository implements CreditLedgerQuery
{
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): Collection
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgerqueryrepository.entriesFor');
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

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgerqueryrepository.balanceAt');
        $entry = CreditEntry::query()
            ->where('account_id', $accountId)
            ->where('seq', $seq)
            ->first();

        return $entry === null ? null : (string) $entry->balance_after;
    }

    public function lastCheckpoint(string $accountId): ?BalanceCheckpointData
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgerqueryrepository.lastCheckpoint');
        $checkpoint = BalanceCheckpoint::query()
            ->where('account_id', $accountId)
            ->orderByDesc('last_seq')
            ->first();

        return $checkpoint?->toData();
    }

    public function entriesAfterCheckpoint(string $accountId, ?BalanceCheckpointData $checkpoint = null): Collection
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgerqueryrepository.entriesAfterCheckpoint');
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
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgerqueryrepository.tailEntryCount');
        $query = CreditEntry::query()->where('account_id', $accountId);
        if ($checkpoint !== null) {
            $query->where('seq', '>', $checkpoint->lastSeq);
        }

        return $query->count();
    }

    public function consumeEntryId(string $referenceType, string $referenceId): ?string
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgerqueryrepository.consumeEntryId');
        $id = CreditEntry::query()
            ->where('entry_type', CreditEntryType::Consume)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * @param  callable(list<CreditEntryData>): void  $callback
     */
    public function chunkConsumeEntriesByReferenceType(string $referenceType, int $size, callable $callback): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgerqueryrepository.chunkConsumeEntriesByReferenceType');
        CreditEntry::query()
            ->where('entry_type', CreditEntryType::Consume)
            ->where('reference_type', $referenceType)
            ->orderBy('id')
            ->chunkById($size, function ($entries) use ($callback): void {
                $callback(array_values($entries->map(
                    static fn (CreditEntry $entry): CreditEntryData => $entry->toData(),
                )->all()));
            });
    }

    public function schoolHolderId(string $accountId): ?string
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgerqueryrepository.schoolHolderId');
        $account = CreditAccount::query()->whereKey($accountId)->first();
        if ($account === null) {
            return null;
        }

        if (! in_array($account->holder_type, ['org_schools', 'SchoolOrg\\Domain\\Models\\School'], true)) {
            return null;
        }

        return $account->holder_id;
    }
}
