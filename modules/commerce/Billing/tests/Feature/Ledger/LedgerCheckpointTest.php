<?php

declare(strict_types=1);

use Billing\Application\Ledger\WriteCheckpoints;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingLedger checkpoints', function (): void {
    it('writes snapshot_balance plus tail sum equal to account balance and repeats are no-op', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            $ledger = app(CreditLedger::class);
            $ledger->grant(accountId: $account->id, amount: '40.0000', periodKey: '2026-09');
            $ledger->consume(
                accountId: $account->id,
                amount: '5.0000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );

            $first = app(WriteCheckpoints::class)->execute();
            expect($first['written'])->toBeGreaterThanOrEqual(1);

            $checkpoint = BalanceCheckpoint::query()->where('account_id', $account->id)->orderByDesc('last_seq')->firstOrFail();
            $tailSum = (string) CreditEntry::query()
                ->where('account_id', $account->id)
                ->where('seq', '>', $checkpoint->last_seq)
                ->sum('delta');

            $fresh = CreditAccount::query()->findOrFail($account->id);
            expect(bcadd((string) $checkpoint->snapshot_balance, $tailSum, 4))->toBe((string) $fresh->balance);

            $second = app(WriteCheckpoints::class)->execute();
            expect($second['written'])->toBe(0)
                ->and($second['skipped'])->toBeGreaterThanOrEqual(1)
                ->and(BalanceCheckpoint::query()->where('account_id', $account->id)->count())->toBe(1);
        });
    });

    it('runs through the billing:checkpoints console command in platform context', function (): void {
        $account = ledgerAccount();
        ledgerGrant(account: $account);

        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            expect(Artisan::call('billing:checkpoints'))->toBe(0)
                ->and(BalanceCheckpoint::query()->count())->toBeGreaterThanOrEqual(1);
        });
    });

    it('seeks the tail after a same-second post-checkpoint entry and does not use OFFSET', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        $frozen = CarbonImmutable::parse('2026-09-19 15:00:00', 'UTC');
        CarbonImmutable::setTestNow($frozen);
        Carbon::setTestNow($frozen);

        try {
            app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account, $frozen): void {
                $ledger = app(CreditLedger::class);
                $ledger->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09');
                $ledger->purchase(accountId: $account->id, amount: '1.0000', referenceType: 'probe', referenceId: (string) Str::uuid7());
                $ledger->purchase(accountId: $account->id, amount: '1.0000', referenceType: 'probe', referenceId: (string) Str::uuid7());

                $first = app(WriteCheckpoints::class)->writeForAccount(
                    accountId: $account->id,
                    asOf: $frozen->modify('+1 hour'),
                    windowStart: $frozen->modify('-1 day'),
                );
                expect($first['written'])->toBe(1);

                $checkpoint = BalanceCheckpoint::query()->where('account_id', $account->id)->orderByDesc('last_seq')->firstOrFail();
                expect($checkpoint->last_seq)->toBe(3)
                    ->and($checkpoint->last_entry_id)->not->toBeNull();

                $ledger->consume(
                    accountId: $account->id,
                    amount: '0.5000',
                    referenceType: 'probe',
                    referenceId: (string) Str::uuid7(),
                );

                $createdAtValues = CreditEntry::query()
                    ->where('account_id', $account->id)
                    ->get()
                    ->map(fn (CreditEntry $entry): int => $entry->created_at->getTimestamp())
                    ->unique();
                expect($createdAtValues)->toHaveCount(1);

                $second = app(WriteCheckpoints::class)->writeForAccount(
                    accountId: $account->id,
                    asOf: $frozen->modify('+2 hours'),
                    windowStart: $frozen->modify('+90 minutes'),
                );
                expect($second['written'])->toBe(1);

                $query = app(CreditLedgerQuery::class);
                $latest = BalanceCheckpoint::query()->where('account_id', $account->id)->orderByDesc('last_seq')->firstOrFail();
                $tailSql = CreditEntry::query()
                    ->where('account_id', $account->id)
                    ->where('seq', '>', $checkpoint->last_seq)
                    ->orderBy('seq')
                    ->toSql();
                expect($tailSql)->toContain('seq')
                    ->and(strtolower($tailSql))->not->toContain('offset');

                $checkpointData = $checkpoint->toData();
                expect($query->entriesAfterCheckpoint(accountId: $account->id, checkpoint: $checkpointData)->pluck('seq')->all())->toBe([4])
                    ->and($query->tailEntryCount(accountId: $account->id, checkpoint: $checkpointData))->toBe(1)
                    ->and($query->balanceAt(accountId: $account->id, seq: 4))->toBe('11.5000')
                    ->and($latest->last_seq)->toBe(4);

                DB::beginTransaction();
                DB::statement('SET LOCAL enable_seqscan = off');
                $plan = DB::select(
                    'EXPLAIN (FORMAT JSON) SELECT id FROM bil_credit_entries WHERE account_id = ? AND seq > ? ORDER BY seq',
                    [$account->id, $checkpoint->last_seq],
                );
                DB::rollBack();
                $json = json_encode($plan, JSON_THROW_ON_ERROR);
                expect($json)->not->toMatch('/"Offset":\s*[1-9]/');
            });
        } finally {
            CarbonImmutable::setTestNow();
            Carbon::setTestNow();
        }
    });
});
