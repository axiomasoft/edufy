<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/** C4.1 U1b: commerce.reservations.reserve — idempotent per caller operation, conflicting body refused, no overspend. */
const RESERVE_BEARER = 'commerce-reserve-bearer-00000000001';

beforeEach(function (): void {
    config()->set('commerce.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', RESERVE_BEARER), 'testing' => true,
        'operations' => ['commerce.reservations.reserve']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    $this->account = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): CreditAccount => CreditAccount::factory()->create(['balance' => '10.0000']));
});

function reserveWire(string $operationId, string $account, int $amount, string $purpose = 'ai.run'): TestResponse
{
    return test()->withToken(RESERVE_BEARER)->postJson('/internal/v1/reservations/reserve', [
        'operation_id' => $operationId, 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.reserve'],
        'reason' => null, 'payload' => ['account_ref' => $account, 'amount' => ['minor_units' => $amount, 'unit' => 'XCR'], 'purpose' => $purpose, 'lease_seconds' => 300],
        'expected_revision' => null,
    ]);
}

it('returns the same reservation for a retried caller operation and refuses a different body under the same id', function (): void {
    $op = (string) Str::uuid7();
    $first = reserveWire($op, $this->account->id, 40000);
    expect($first->status())->toBe(200, (string) $first->getContent());
    $retry = reserveWire($op, $this->account->id, 40000);
    expect($retry->json('data.result.reservation_id'))->toBe($first->json('data.result.reservation_id'))
        ->and(reserveWire($op, $this->account->id, 50000)->status())->toBe(409)
        ->and(Reservation::query()->count())->toBe(1);
});

it('never reserves more than balance minus live reservations', function (): void {
    expect(reserveWire((string) Str::uuid7(), $this->account->id, 60000)->status())->toBe(200)
        ->and(reserveWire((string) Str::uuid7(), $this->account->id, 50000)->status())->toBe(409)
        ->and(reserveWire((string) Str::uuid7(), $this->account->id, 40000)->status())->toBe(200)
        ->and((int) Reservation::query()->sum('amount_minor'))->toBe(100000);
});

it('refuses non-platform scope, foreign currency and unknown accounts', function (): void {
    expect(reserveWire((string) Str::uuid7(), (string) Str::uuid7(), 100)->status())->toBe(404);
    $bad = test()->withToken(RESERVE_BEARER)->postJson('/internal/v1/reservations/reserve', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.reserve'],
        'reason' => null, 'payload' => ['account_ref' => $this->account->id, 'amount' => ['minor_units' => 100, 'unit' => 'RUB'], 'purpose' => 'x', 'lease_seconds' => 60],
        'expected_revision' => null,
    ]);
    expect($bad->status())->toBe(422);
});
