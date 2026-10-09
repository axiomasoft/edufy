<?php

declare(strict_types=1);

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Detectors\AccountBalanceMismatchDetector;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Tenancy\TenantContext;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 2', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        billingRunDetector(fn () => app(CreditLedger::class)->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09'));

        expect(billingRunDetector(fn () => app(AccountBalanceMismatchDetector::class)->accountIds()))->toBe([]);
    });

    it('detector returns accounts whose balance diverges from the last balance_after', function (): void {
        $account = ledgerAccount(balance: '0.0000');

        billingRunDetector(function () use ($account): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09');
            CreditAccount::query()->whereKey($account->id)->update(['balance' => '99.0000']);
        });

        expect(billingRunDetector(fn () => app(AccountBalanceMismatchDetector::class)->accountIds()))->toBe([$account->id]);
    });

    it('rejects updating ledger rows at the database layer', function (): void {
        $account = ledgerAccount();

        $entryId = billingRunDetector(function () use ($account): string {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '5.0000', periodKey: '2026-09');

            return (string) CreditEntry::query()->where('account_id', $account->id)->value('id');
        });

        expect(fn () => DB::update('UPDATE bil_credit_entries SET delta = ? WHERE id = ?', ['9.0000', $entryId]))
            ->toThrow(QueryException::class);
    });
});
