<?php

declare(strict_types=1);

use Billing\Application\Ledger\WriteCheckpoints;
use Billing\Application\Reconciliation\ReconcileChain;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditEntry;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;

require_once __DIR__.'/../Ledger/support.php';

uses(RefreshDatabase::class)->group('BillingReconciliation');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('Billing chain reconciliation', function (): void {
    it('detects an artificial chain break and records an incident without mutating the ledger', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        app(TenantContext::class)->runPlatform(function () use ($account): void {
            $ledger = app(CreditLedger::class);
            $ledger->grant(accountId: $account->id, amount: '50.0000', periodKey: '2026-09');
            $ledger->consume(
                accountId: $account->id,
                amount: '5.0000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );

            app(WriteCheckpoints::class)->writeForAccount(
                accountId: $account->id,
                asOf: now()->toDateTimeImmutable(),
                windowStart: now()->subDay()->toDateTimeImmutable(),
            );

            $tail = ledgerChainTail(accountId: $account->id);
            $brokenId = (string) Str::uuid7();

            DB::table('bil_credit_entries')->insert([
                'id' => $brokenId,
                'account_id' => $account->id,
                'prev_entry_id' => $tail->id,
                'seq' => $tail->seq + 1,
                'delta' => '-1.0000',
                'balance_after' => '999.0000',
                'entry_type' => 'consume',
                'reference_type' => 'probe',
                'reference_id' => (string) Str::uuid7(),
                'created_at' => now()->addSecond(),
            ]);

            $beforeCount = CreditEntry::query()->where('account_id', $account->id)->count();
            $result = app(ReconcileChain::class)->reconcileAccount(accountId: $account->id);

            expect($result['chain_breaks'])->toBeGreaterThanOrEqual(1)
                ->and(CreditEntry::query()->where('account_id', $account->id)->count())->toBe($beforeCount)
                ->and(DomainEventOutbox::query()->where('name', 'billing.chain.break')->count())->toBeGreaterThanOrEqual(1)
                ->and(AuditLog::query()->where('action', 'billing.reconcile.chain_break')->count())->toBeGreaterThanOrEqual(1);
        });
    });

    it('reconciles only the checkpoint tail and publishes the measured row count', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        app(TenantContext::class)->runPlatform(function () use ($account): void {
            $ledger = app(CreditLedger::class);
            for ($i = 0; $i < 5; $i++) {
                $ledger->grant(accountId: $account->id, amount: '1.0000', periodKey: '2026-09-'.$i);
            }

            app(WriteCheckpoints::class)->writeForAccount(
                accountId: $account->id,
                asOf: now()->toDateTimeImmutable(),
                windowStart: now()->subDay()->toDateTimeImmutable(),
            );

            for ($i = 0; $i < 3; $i++) {
                $ledger->consume(
                    accountId: $account->id,
                    amount: '0.1000',
                    referenceType: 'probe',
                    referenceId: (string) Str::uuid7(),
                );
            }

            $result = app(ReconcileChain::class)->reconcileAccount(accountId: $account->id);

            expect($result['tail_rows'])->toBe(3)
                ->and($result['chain_breaks'])->toBe(0)
                ->and(CreditEntry::query()->where('account_id', $account->id)->count())->toBe(8);
        });
    });

    it('reports accounts without checkpoints instead of silently replaying history', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        app(TenantContext::class)->runPlatform(function () use ($account): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09');

            $result = app(ReconcileChain::class)->execute(fullReplay: false);

            expect($result['accounts_without_checkpoint'])->toContain($account->id)
                ->and($result['tail_rows_read'])->toBe(0);
        });
    });

    it('runs through the billing:reconcile:chain console command', function (): void {
        $account = ledgerAccount();
        ledgerGrant(account: $account);
        app(TenantContext::class)->runPlatform(fn () => app(WriteCheckpoints::class)->execute());

        app(TenantContext::class)->runPlatform(function (): void {
            expect(Artisan::call('billing:reconcile:chain'))->toBe(0);
        });
    });

    it('replays a same-second tail after checkpoint without scanning earlier seq', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        $frozen = CarbonImmutable::parse('2026-09-19 16:00:00', 'UTC');
        CarbonImmutable::setTestNow($frozen);
        Carbon::setTestNow($frozen);

        try {
            app(TenantContext::class)->runPlatform(function () use ($account, $frozen): void {
                $ledger = app(CreditLedger::class);
                for ($i = 0; $i < 5; $i++) {
                    $ledger->grant(accountId: $account->id, amount: '1.0000', periodKey: '2026-09-'.$i);
                }

                app(WriteCheckpoints::class)->writeForAccount(
                    accountId: $account->id,
                    asOf: $frozen->modify('+1 hour'),
                    windowStart: $frozen->modify('-1 day'),
                );

                $ledger->consume(
                    accountId: $account->id,
                    amount: '0.1000',
                    referenceType: 'probe',
                    referenceId: (string) Str::uuid7(),
                );

                $sql = [];
                DB::listen(function ($query) use (&$sql): void {
                    $sql[] = $query->sql;
                });

                $result = app(ReconcileChain::class)->reconcileAccount(accountId: $account->id);

                expect($result['tail_rows'])->toBe(1)
                    ->and($result['chain_breaks'])->toBe(0);

                $entrySelects = collect($sql)->filter(
                    fn (string $statement): bool => str_contains($statement, 'bil_credit_entries') && str_contains($statement, 'seq'),
                );
                expect($entrySelects->isNotEmpty())->toBeTrue();
            });
        } finally {
            CarbonImmutable::setTestNow();
            Carbon::setTestNow();
        }
    });
});
