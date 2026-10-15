<?php

declare(strict_types=1);

use Billing\Application\Ledger\CreditLedgerService;
use Billing\Domain\Events\CreditBalanceLow;
use Billing\Domain\Events\CreditBurnRateAlert;
use Billing\Domain\Models\CreditAccount;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C4.1: the consume path (reservation capture) publishes the low-balance and burn-rate alerts through the local EventBus,
 * i.e. into the owner outbox (carrier_outbox) in the same transaction; no foreign table or synchronous call.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    BillingPolicy::forPlatform();
});

function consumeOnPlatform(callable $fn): mixed
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), $fn);
}

it('publishes billing.balance.low once into the outbox when consume crosses the account threshold', function (): void {
    $account = consumeOnPlatform(fn (): CreditAccount => CreditAccount::factory()->create(['balance' => '10.0000', 'low_balance_threshold' => '5.0000']));
    $ledger = app(CreditLedgerService::class);

    consumeOnPlatform(fn () => $ledger->consume($account->id, '3.0000', 'bil_reservation', (string) Str::uuid7()));
    expect(DB::table('carrier_outbox')->where('name', CreditBalanceLow::name())->count())->toBe(0);

    consumeOnPlatform(fn () => $ledger->consume($account->id, '4.0000', 'bil_reservation', (string) Str::uuid7()));
    consumeOnPlatform(fn () => $ledger->consume($account->id, '1.0000', 'bil_reservation', (string) Str::uuid7()));

    expect(DB::table('carrier_outbox')->where('name', CreditBalanceLow::name())->count())->toBe(1);
});

it('publishes billing.burn.threshold into the outbox when consume passes a grant threshold', function (): void {
    $account = consumeOnPlatform(fn (): CreditAccount => CreditAccount::factory()->create(['balance' => '0.0000']));
    $ledger = app(CreditLedgerService::class);
    consumeOnPlatform(fn () => $ledger->grant($account->id, '100.0000', now()->format('Y-m')));

    consumeOnPlatform(fn () => $ledger->consume($account->id, '80.0000', 'bil_reservation', (string) Str::uuid7()));

    expect(DB::table('carrier_outbox')->where('name', CreditBurnRateAlert::name())->count())->toBeGreaterThanOrEqual(1);
});
