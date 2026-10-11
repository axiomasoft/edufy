<?php

declare(strict_types=1);

use Billing\Application\Ledger\AppendEntry;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Ledger\LedgerTailLocator;
use Billing\Infrastructure\Ledger\LedgerTailQuery;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Domain\Models\DomainEventOutbox;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingLedger append path', function (): void {
    it('builds a continuous balance_after chain and syncs account balance', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '50.0000', periodKey: '2026-09');
            app(CreditLedger::class)->consume(
                accountId: $account->id,
                amount: '7.5000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );

            $entries = CreditEntry::query()->where('account_id', $account->id)->orderBy('seq')->get();
            expect($entries)->toHaveCount(2);
            expect($entries[0]->prev_entry_id)->toBeNull()
                ->and($entries[1]->prev_entry_id)->toBe($entries[0]->id)
                ->and(bcsub((string) $entries[1]->balance_after, (string) $entries[0]->balance_after, 4))->toBe((string) $entries[1]->delta);

            $fresh = CreditAccount::query()->findOrFail($account->id);
            expect((string) $fresh->balance)->toBe((string) $entries->last()->balance_after);
        });
    });

    it('publishes billing.entry.appended to the outbox', function (): void {
        $account = ledgerAccount();

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09');
            expect(DomainEventOutbox::query()->where('name', 'billing.entry.appended')->count())->toBe(1);
        });
    });

    it('rejects direct update and delete on bil_credit_entries at the database layer', function (): void {
        $account = ledgerAccount();
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '5.0000', periodKey: '2026-09');
            $entryId = CreditEntry::query()->where('account_id', $account->id)->value('id');

            expect(fn () => DB::update('UPDATE bil_credit_entries SET delta = ? WHERE id = ?', ['9.0000', $entryId]))
                ->toThrow(QueryException::class);
            expect(fn () => DB::delete('DELETE FROM bil_credit_entries WHERE id = ?', [$entryId]))
                ->toThrow(QueryException::class);
        });
    });

    it('exposes read queries for entries and balanceAt', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '12.0000', periodKey: '2026-09');
            app(CreditLedger::class)->consume(
                accountId: $account->id,
                amount: '2.0000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );

            $query = app(CreditLedgerQuery::class);
            expect($query->entriesFor(accountId: $account->id)->count())->toBe(2)
                ->and($query->balanceAt(accountId: $account->id, seq: 2))->toBe('10.0000');
        });
    });

    it('orders three same-second entries by seq and keeps chain after a later entry with the same created_at', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        $frozen = CarbonImmutable::parse('2026-09-19 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($frozen);
        Carbon::setTestNow($frozen);

        try {
            app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
                $ledger = app(CreditLedger::class);
                $ledger->grant(accountId: $account->id, amount: '30.0000', periodKey: '2026-09');
                $ledger->purchase(
                    accountId: $account->id,
                    amount: '5.0000',
                    referenceType: 'probe',
                    referenceId: (string) Str::uuid7(),
                );
                $ledger->purchase(
                    accountId: $account->id,
                    amount: '5.0000',
                    referenceType: 'probe',
                    referenceId: (string) Str::uuid7(),
                );

                $sameSecond = CreditEntry::query()->where('account_id', $account->id)->orderBy('seq')->get();
                expect($sameSecond)->toHaveCount(3);
                expect($sameSecond->map(fn (CreditEntry $entry): int => $entry->created_at->getTimestamp())->unique()->count())->toBe(1);
                expect($sameSecond->pluck('seq')->all())->toBe([1, 2, 3]);
                expect($sameSecond[0]->prev_entry_id)->toBeNull()
                    ->and($sameSecond[1]->prev_entry_id)->toBe($sameSecond[0]->id)
                    ->and($sameSecond[2]->prev_entry_id)->toBe($sameSecond[1]->id);

                $query = app(CreditLedgerQuery::class);
                expect($query->entriesFor(accountId: $account->id)->pluck('id')->all())
                    ->toBe($sameSecond->pluck('id')->all())
                    ->and($query->balanceAt(accountId: $account->id, seq: 3))->toBe('40.0000');
            });
        } finally {
            CarbonImmutable::setTestNow();
            Carbon::setTestNow();
        }
    });

    it('retries a stale tail unique violation on a savepoint without aborting the caller transaction', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            $ledger = app(CreditLedger::class);
            $ledger->grant(accountId: $account->id, amount: '20.0000', periodKey: '2026-09');
            $genesis = ledgerChainTail(accountId: $account->id);
            DB::table('bil_credit_entries')->insert([
                'id' => (string) Str::uuid7(),
                'account_id' => $account->id,
                'prev_entry_id' => $genesis->id,
                'seq' => $genesis->seq + 1,
                'delta' => '1.0000',
                'balance_after' => bcadd((string) $genesis->balance_after, '1.0000', 4),
                'entry_type' => 'purchase',
                'reference_type' => 'stale_tail_probe',
                'reference_id' => (string) Str::uuid7(),
                'created_at' => now(),
            ]);

            $inner = app(LedgerTailQuery::class);
            $state = (object) ['calls' => 0];
            app()->instance(LedgerTailLocator::class, new class($inner, $state, $genesis) implements LedgerTailLocator
            {
                public function __construct(
                    private LedgerTailQuery $inner,
                    private object $state,
                    private CreditEntry $stale,
                ) {}

                public function tail(string $accountId): ?CreditEntry
                {
                    $this->state->calls++;
                    if ($this->state->calls === 1) {
                        return $this->stale;
                    }

                    return $this->inner->tail(accountId: $accountId);
                }
            });
            app()->forgetInstance(AppendEntry::class);
            app()->forgetInstance(CreditLedger::class);

            DB::transaction(function () use ($account): void {
                app(CreditLedger::class)->consume(
                    accountId: $account->id,
                    amount: '2.0000',
                    referenceType: 'probe',
                    referenceId: (string) Str::uuid7(),
                );
            });

            $entries = CreditEntry::query()->where('account_id', $account->id)->orderBy('seq')->get();
            expect($entries)->toHaveCount(3)
                ->and($state->calls)->toBeGreaterThanOrEqual(2);
            expect($entries[0]->prev_entry_id)->toBeNull()
                ->and($entries[1]->prev_entry_id)->toBe($entries[0]->id)
                ->and($entries[2]->prev_entry_id)->toBe($entries[1]->id)
                ->and((string) CreditAccount::query()->findOrFail($account->id)->balance)->toBe((string) $entries->last()->balance_after);
        });
    });
});
