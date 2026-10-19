<?php

declare(strict_types=1);

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Detectors\ChainBreakDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 53', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(ChainBreakDetector::class)->accountIds()))->toBe([]);
    });

    it('detector returns accounts with a broken balance_after chain', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        billingRunDetector(function () use ($account): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '50.0000', periodKey: '2026-09');
            $tail = ledgerChainTail(accountId: $account->id);

            DB::table('bil_credit_entries')->insert([
                'id' => (string) Str::uuid7(),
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
        });

        expect(billingRunDetector(fn () => app(ChainBreakDetector::class)->accountIds()))->toBe([$account->id]);
    });

    it('rejects repairing chain equation A through UPDATE on the ledger', function (): void {
        $account = ledgerAccount();
        $entryId = billingRunDetector(function () use ($account): string {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '5.0000', periodKey: '2026-09');

            return (string) CreditEntry::query()->where('account_id', $account->id)->value('id');
        });

        expect(fn () => DB::update('UPDATE bil_credit_entries SET balance_after = ? WHERE id = ?', ['5.0000', $entryId]))
            ->toThrow(QueryException::class);
    });
});
