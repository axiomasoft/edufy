<?php

declare(strict_types=1);

use Billing\Application\Reservations\SettleReservation;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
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
        'operations' => ['commerce.reservations.reserve', 'commerce.reservations.capture', 'commerce.reservations.release',
            'commerce.reservations.renew', 'commerce.reservations.status']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    BillingPolicy::forPlatform();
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

function settleWire(string $op, array $payload): TestResponse
{
    return test()->withToken(RESERVE_BEARER)->postJson('/internal/v1/reservations/'.$op, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.'.$op],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

it('captures once (replay same answer), refuses release after capture and over-capture', function (): void {
    $id = reserveWire((string) Str::uuid7(), $this->account->id, 30000)->json('data.result.reservation_id');
    expect(settleWire('capture', ['reservation_id' => $id, 'amount' => ['minor_units' => 40000, 'unit' => 'XCR']])->status())->toBe(409);
    $capture = settleWire('capture', ['reservation_id' => $id, 'amount' => ['minor_units' => 25000, 'unit' => 'XCR']]);
    expect($capture->status())->toBe(200, (string) $capture->getContent())->and($capture->json('data.result.state'))->toBe('captured')
        ->and(settleWire('capture', ['reservation_id' => $id, 'amount' => ['minor_units' => 25000, 'unit' => 'XCR']])->json('data.result.state'))->toBe('captured')
        ->and(settleWire('release', ['reservation_id' => $id])->status())->toBe(409)
        ->and(Reservation::query()->findOrFail($id)->captured_minor)->toBe(25000);
});

it('releases once and refuses capture after release', function (): void {
    $id = reserveWire((string) Str::uuid7(), $this->account->id, 30000)->json('data.result.reservation_id');
    expect(settleWire('release', ['reservation_id' => $id])->json('data.result.state'))->toBe('released')
        ->and(settleWire('release', ['reservation_id' => $id])->json('data.result.state'))->toBe('released')
        ->and(settleWire('capture', ['reservation_id' => $id, 'amount' => ['minor_units' => 100, 'unit' => 'XCR']])->status())->toBe(409);
});

function statusWire(string $id): TestResponse
{
    return test()->withToken(RESERVE_BEARER)->postJson('/internal/v1/reservations/status', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.status'],
        'reason' => null, 'payload' => ['reservation_id' => $id],
    ]);
}

it('renews a live lease (never shortens) and reports status with the lease', function (): void {
    $id = reserveWire((string) Str::uuid7(), $this->account->id, 10000)->json('data.result.reservation_id');
    $before = Reservation::query()->findOrFail($id)->lease_until;
    $renew = settleWire('renew', ['reservation_id' => $id, 'lease_seconds' => 900]);
    expect($renew->status())->toBe(200, (string) $renew->getContent())
        ->and(Reservation::query()->findOrFail($id)->lease_until->greaterThan($before))->toBeTrue()
        ->and(settleWire('renew', ['reservation_id' => $id, 'lease_seconds' => 0])->json('data.result.lease_expires_at'))->toBe($renew->json('data.result.lease_expires_at'));
    $status = statusWire($id);
    expect($status->status())->toBe(200, (string) $status->getContent())
        ->and($status->json('data.result.state'))->toBe('reserved')
        ->and($status->json('data.result.lease_expires_at'))->toBe($renew->json('data.result.lease_expires_at'));
});

it('retains expired custody and permits known outcome capture without renewing dispatch', function (): void {
    $id = reserveWire((string) Str::uuid7(), $this->account->id, 10000)->json('data.result.reservation_id');
    $this->travel(301)->seconds();
    $direct = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): Reservation => app(SettleReservation::class)->status('ai', $id));
    expect($direct->state)->toBe('expired')
        ->and(statusWire($id)->json('data.result.state'))->toBe('expired')
        ->and(settleWire('renew', ['reservation_id' => $id, 'lease_seconds' => 900])->status())->toBe(409)
        ->and(Reservation::query()->findOrFail($id)->state)->toBe('reserved')
        ->and(settleWire('capture', ['reservation_id' => $id, 'amount' => ['minor_units' => 1, 'unit' => 'XCR']])->status())->toBe(200)
        ->and(statusWire((string) Str::uuid7())->status())->toBe(404);
});

it('resolves the AI logical holder reference inside Commerce and keeps the opaque account in custody', function (): void {
    $school = (string) Str::uuid7();
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->forceFill(['holder_type' => 'org_schools', 'holder_id' => $school])->save());
    $op = (string) Str::uuid7();
    $first = reserveWire($op, 'school:'.$school, 40000);
    expect($first->status())->toBe(200, (string) $first->getContent())
        ->and(reserveWire($op, 'school:'.$school, 40000)->json('data.result.reservation_id'))->toBe($first->json('data.result.reservation_id'))
        ->and(Reservation::query()->sole()->account_ref)->toBe($this->account->id)
        ->and(reserveWire((string) Str::uuid7(), 'school:'.Str::uuid7(), 100)->status())->toBe(404)
        ->and(reserveWire((string) Str::uuid7(), 'school:invalid', 100)->status())->toBe(404);
});

it('keeps expired holds funded across competing reserves and every kind of ledger debit', function (): void {
    $id = reserveWire((string) Str::uuid7(), $this->account->id, 100000)->json('data.result.reservation_id');
    $this->travel(301)->seconds();
    expect(reserveWire((string) Str::uuid7(), $this->account->id, 1)->status())->toBe(409);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($id): void {
        $ledger = app(CreditLedger::class);
        foreach ([fn () => $ledger->refund($this->account->id, '1', 'payment', (string) Str::uuid7()),
            fn () => $ledger->expiry($this->account->id, '1'),
            fn () => $ledger->adjustment($this->account->id, '-1', 'operator'),
            fn () => $ledger->consume($this->account->id, '1', 'other', (string) Str::uuid7())] as $debit) {
            expect($debit)->toThrow(LogicException::class, 'reserved credits')
                ->and($this->account->refresh()->balance)->toBe('10.0000');
        }
        expect(app(SettleReservation::class)->capture('ai', $id, 100000)->state)->toBe('captured')
            ->and($this->account->refresh()->balance)->toBe('0.0000');
    });
});
