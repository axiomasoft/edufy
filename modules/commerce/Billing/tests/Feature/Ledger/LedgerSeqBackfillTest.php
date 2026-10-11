<?php

declare(strict_types=1);

use Billing\Application\Ledger\BackfillLedgerSeq;
use Billing\Domain\Models\CreditEntry;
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

describe('BillingLedger seq backfill', function (): void {
    it('matches stored seq to the prev_entry_id walk on a healthy chain', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        ledgerGrant(account: $account, amount: '10.0000');

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            $plan = app(BackfillLedgerSeq::class)->planForAccount(accountId: $account->id);
            expect($plan['reason'])->toBeNull()
                ->and($plan['assignments'])->toHaveCount(1)
                ->and($plan['stored'])->toBe($plan['assignments']);

            expect(Artisan::call('billing:ledger:backfill-seq'))->toBe(0);
        });
    });

    it('stops on a disconnected chain instead of sorting leftovers by created_at', function (): void {
        $origin = ledgerAccount(balance: '0.0000');
        $orphan = ledgerAccount(balance: '0.0000');
        ledgerGrant(account: $origin, amount: '10.0000');

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($origin, $orphan): void {
            $foreign = ledgerChainTail(accountId: $origin->id);
            DB::table('bil_credit_entries')->insert([
                'id' => (string) Str::uuid7(),
                'account_id' => $orphan->id,
                'prev_entry_id' => $foreign->id,
                'seq' => 1,
                'delta' => '1.0000',
                'balance_after' => '1.0000',
                'entry_type' => 'purchase',
                'created_at' => now(),
            ]);

            $plan = app(BackfillLedgerSeq::class)->planForAccount(accountId: $orphan->id);
            expect($plan['reason'])->toBe('missing_genesis');

            expect(fn () => app(BackfillLedgerSeq::class)->apply())
                ->toThrow(LogicException::class);
            expect(Artisan::call('billing:ledger:backfill-seq'))->toBe(1);
            expect(CreditEntry::query()->where('account_id', $orphan->id)->value('seq'))->toBe(1);
        });
    });
});
