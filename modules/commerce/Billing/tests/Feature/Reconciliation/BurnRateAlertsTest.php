<?php

declare(strict_types=1);

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Ledger/support.php';

uses(RefreshDatabase::class)->group('BillingReconciliation');

beforeEach(function (): void {
    seedBillingLedger();
    Cache::flush();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingReconciliation burn-rate alerts', function (): void {
    it('fires each burn threshold once per period', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        $periodKey = now()->format('Y-m');

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account, $periodKey): void {
            $ledger = app(CreditLedger::class);
            $ledger->grant(accountId: $account->id, amount: '100.0000', periodKey: $periodKey);
            // The threshold is grant-relative; the extra debit is funded by purchased credits.
            $ledger->purchase($account->id, '1.0000', 'payment', (string) Str::uuid7());
            $ledger->consume(
                accountId: $account->id,
                amount: '76.0000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );
            $ledger->consume(
                accountId: $account->id,
                amount: '14.0000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );
            $ledger->consume(
                accountId: $account->id,
                amount: '10.0000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );

            $events = DB::table('carrier_outbox')->where('name', 'billing.burn.threshold')->get()->map(fn ($row) => (object) ['payload' => json_decode((string) $row->payload, true)]);
            $thresholds = $events->map(fn ($row) => $row->payload['threshold_percent'] ?? null)->all();

            expect($thresholds)->toContain(75, 90, 100)
                ->and($events->where('payload.threshold_percent', 75)->count())->toBe(1)
                ->and($events->where('payload.threshold_percent', 90)->count())->toBe(1)
                ->and($events->where('payload.threshold_percent', 100)->count())->toBe(1);

            $ledger->consume(
                accountId: $account->id,
                amount: '0.0100',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );

            expect(DB::table('carrier_outbox')->where('name', 'billing.burn.threshold')->count())->toBe(3);
        });
    });

    it('fires low-balance alerts only once until balance recovers', function (): void {
        $account = app(TenantContext::class)->runFor(TenantKey::platform(), function (): CreditAccount {
            $school = SchoolRef::create();

            return CreditAccount::factory()->create([
                'holder_type' => $school->getMorphClass(),
                'holder_id' => $school->id,
                'balance' => '0.0000',
                'low_balance_threshold' => '20.0000',
            ]);
        });

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            $ledger = app(CreditLedger::class);
            $ledger->grant(accountId: $account->id, amount: '30.0000', periodKey: now()->format('Y-m'));
            $ledger->consume(
                accountId: $account->id,
                amount: '15.0000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );
            $ledger->consume(
                accountId: $account->id,
                amount: '10.0000',
                referenceType: 'probe',
                referenceId: (string) Str::uuid7(),
            );

            expect(DB::table('carrier_outbox')->where('name', 'billing.balance.low')->count())->toBe(1);
        });
    });
});
