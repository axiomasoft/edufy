<?php

declare(strict_types=1);

namespace Billing\Application\Reconciliation;

use Billing\Contracts\BalanceCheckpointData;
use Billing\Contracts\CreditEntryData;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Ledger\LedgerTailLocator;
use Billing\Infrastructure\Metrics\BillingMetrics;
use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final readonly class ReconcileChain
{
    public function __construct(
        private CreditLedgerQuery|false|null $query = null,
        private LedgerTailLocator|false|null $tails = null,
        private ChainBreakIncident|false|null $incidents = null,
        private BillingMetrics|false|null $metrics = null,
    ) {}

    /**
     * @return array{
     *     accounts_checked:int,
     *     tail_rows_read:int,
     *     chain_breaks:int,
     *     accounts_without_checkpoint:list<string>,
     *     full_replay:bool,
     *     replay_cost_rows:?int
     * }
     */
    public function execute(bool $fullReplay = false): array
    {
        $accountsChecked = 0;
        $tailRowsRead = 0;
        $chainBreaks = 0;
        $accountsWithoutCheckpoint = [];

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.reconciliation.reconcilechain.execute');
        CreditAccount::query()->orderBy('id')->chunkById(100, function ($accounts) use (
            $fullReplay,
            &$accountsChecked,
            &$tailRowsRead,
            &$chainBreaks,
            &$accountsWithoutCheckpoint,
        ): void {
            foreach ($accounts as $account) {
                $result = $this->reconcileAccount(accountId: (string) $account->id, fullReplay: $fullReplay);
                $accountsChecked++;
                $tailRowsRead += $result['tail_rows'];
                $chainBreaks += $result['chain_breaks'];

                if ($result['missing_checkpoint']) {
                    $accountsWithoutCheckpoint[] = (string) $account->id;
                }
            }
        });

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->metrics, \Billing\Infrastructure\Metrics\BillingMetrics::class)->recordTailRowsRead(count: $tailRowsRead);

        return [
            'accounts_checked' => $accountsChecked,
            'tail_rows_read' => $tailRowsRead,
            'chain_breaks' => $chainBreaks,
            'accounts_without_checkpoint' => $accountsWithoutCheckpoint,
            'full_replay' => $fullReplay,
            'replay_cost_rows' => $fullReplay ? $tailRowsRead : null,
        ];
    }

    /**
     * @return array{tail_rows:int, chain_breaks:int, missing_checkpoint:bool}
     */
    public function reconcileAccount(string $accountId, bool $fullReplay = false): array
    {
        $checkpoint = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->query, \Billing\Contracts\CreditLedgerQuery::class)->lastCheckpoint(accountId: $accountId);

        if ($checkpoint === null && ! $fullReplay) {
            return ['tail_rows' => 0, 'chain_breaks' => 0, 'missing_checkpoint' => true];
        }

        if ($checkpoint !== null) {
            $ageHours = (new DateTimeImmutable)->getTimestamp() - $checkpoint->asOf->getTimestamp();
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->metrics, \Billing\Infrastructure\Metrics\BillingMetrics::class)->recordCheckpointAgeHours(hours: $ageHours / 3600);
        }

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.reconciliation.reconcilechain.reconcileAccount');
        $tail = $fullReplay
            ? CreditEntry::query()->where('account_id', $accountId)->orderBy('seq')->get()
                ->map(static fn (CreditEntry $entry): CreditEntryData => $entry->toData())
            : \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->query, \Billing\Contracts\CreditLedgerQuery::class)->entriesAfterCheckpoint(accountId: $accountId, checkpoint: $checkpoint);

        $account = CreditAccount::query()->findOrFail($accountId);
        $chainBreaks = $this->validateTail(
            accountId: $accountId,
            accountBalance: $account->balance,
            tail: $tail,
            checkpoint: $fullReplay ? null : $checkpoint,
        );

        return [
            'tail_rows' => $tail->count(),
            'chain_breaks' => $chainBreaks,
            'missing_checkpoint' => false,
        ];
    }

    /**
     * @param  numeric-string  $accountBalance
     * @param  Collection<int, CreditEntryData>  $tail
     */
    private function validateTail(
        string $accountId,
        string $accountBalance,
        Collection $tail,
        ?BalanceCheckpointData $checkpoint,
    ): int {
        $breaks = 0;
        $previousBalance = $checkpoint !== null ? $checkpoint->snapshotBalance : '0.0000';
        $previousEntryId = null;

        if ($checkpoint !== null && $checkpoint->lastSeq > 0) {
            $anchor = $this->anchor(accountId: $accountId, checkpoint: $checkpoint);

            if ($anchor !== null) {
                $previousBalance = $anchor->balanceAfter;
                $previousEntryId = $anchor->id;
            }
        }

        foreach ($tail as $entry) {
            if ($previousEntryId !== null && $entry->prevEntryId !== $previousEntryId) {
                if ($this->reportBreak(accountId: $accountId, entry: $entry, reason: 'prev_entry_mismatch')) {
                    $breaks++;
                }

                continue;
            }

            $expected = bcadd($previousBalance, $entry->delta, 4);
            if (bccomp($expected, $entry->balanceAfter, 4) !== 0) {
                if ($this->reportBreak(accountId: $accountId, entry: $entry, reason: 'balance_delta_mismatch', details: [
                    'expected' => $expected,
                    'actual' => $entry->balanceAfter,
                    'previous_balance' => $previousBalance,
                ])) {
                    $breaks++;
                }
            }

            $previousBalance = $entry->balanceAfter;
            $previousEntryId = $entry->id;
        }

        $lastEntry = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tails, \Billing\Infrastructure\Ledger\LedgerTailLocator::class)->tail(accountId: $accountId);

        if ($lastEntry !== null && bccomp($accountBalance, $lastEntry->balance_after, 4) !== 0) {
            $lastData = $lastEntry->toData();
            if ($this->reportBreak(accountId: $accountId, entry: $lastData, reason: 'account_balance_mismatch', details: [
                'account_balance' => $accountBalance,
                'last_entry_balance' => $lastData->balanceAfter,
            ])) {
                $breaks++;
            }
        }

        return $breaks;
    }

    private function anchor(string $accountId, BalanceCheckpointData $checkpoint): ?CreditEntryData
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.reconciliation.reconcilechain.anchor');
        if ($checkpoint->lastEntryId !== null) {
            $byId = CreditEntry::query()
                ->where('account_id', $accountId)
                ->whereKey($checkpoint->lastEntryId)
                ->first();
            if ($byId !== null) {
                return $byId->toData();
            }
        }

        $bySeq = CreditEntry::query()
            ->where('account_id', $accountId)
            ->where('seq', $checkpoint->lastSeq)
            ->first();

        return $bySeq?->toData();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function reportBreak(string $accountId, CreditEntryData $entry, string $reason, array $details = []): bool
    {
        $cacheKey = "billing.chain_break.{$accountId}.{$entry->id}.{$reason}";
        if (Cache::has($cacheKey)) {
            return false;
        }

        Cache::forever($cacheKey, true);
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->incidents, \Billing\Application\Reconciliation\ChainBreakIncident::class)->record(
            accountId: $accountId,
            entryId: $entry->id,
            reason: $reason,
            details: $details,
        );

        return true;
    }
}
