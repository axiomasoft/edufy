<?php

declare(strict_types=1);

use Billing\Application\Reservations\SettleReservation;
use Billing\Contracts\PaymentProviderPort;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/**
 * CONTOUR-06: AI lease -> commerce.reservations.reserve/status/renew/capture/release -> ledger consume.
 * Billium boundary (docs/03_Dev/integrations/billium.requirements.md, Conformance): no HTTP to a payment provider
 * and the idempotency key stays stored with its input, so a retry is answered from custody and never repeats the effect.
 */
const CONTOUR_RESERVATION_BEARER = 'commerce-reservation-contour-bearer-000001';

beforeEach(function (): void {
    config()->set('commerce.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', CONTOUR_RESERVATION_BEARER), 'testing' => true,
        'operations' => ['commerce.reservations.reserve', 'commerce.reservations.capture', 'commerce.reservations.release',
            'commerce.reservations.renew', 'commerce.reservations.status']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    BillingPolicy::forPlatform();
    $this->account = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): CreditAccount => CreditAccount::factory()->create(['balance' => '10.0000']));
    // Any outbound HTTP or provider call inside the contour is a defect: the reservation never leaves Billing.
    Http::preventStrayRequests();
    Http::fake();
    $this->provider = new class implements PaymentProviderPort
    {
        public int $calls = 0;

        public function createPayment(string $invoiceId, string $amount, string $currency, array $metadata = []): array
        {
            $this->calls++;
            throw new LogicException('The reservation contour must not reach the payment provider.');
        }

        public function verifyWebhook(string $provider, array $headers, array $payload): array
        {
            $this->calls++;
            throw new LogicException('The reservation contour must not reach the payment provider.');
        }

        public function refund(string $paymentId, string $amount, array $metadata = []): void
        {
            $this->calls++;
            throw new LogicException('The reservation contour must not reach the payment provider.');
        }
    };
    app()->instance(PaymentProviderPort::class, $this->provider);
});

function contourWire(string $verb, string $operationId, array $payload): TestResponse
{
    return test()->withToken(CONTOUR_RESERVATION_BEARER)->postJson('/internal/v1/reservations/'.$verb, [
        'operation_id' => $operationId, 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.'.$verb],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

function contourReserve(string $account, string $operationId, int $minor = 30000): TestResponse
{
    return contourWire('reserve', $operationId, ['account_ref' => $account,
        'amount' => ['minor_units' => $minor, 'unit' => 'XCR'], 'purpose' => 'ai.run', 'lease_seconds' => 300]);
}

function contourBalance(CreditAccount $account): string
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), fn (): string => $account->fresh()->balance);
}

it('runs reserve, status, renew and capture without a provider call and keeps every idempotency key stored', function (): void {
    $reserveKey = (string) Str::uuid7();
    $captureKey = (string) Str::uuid7();
    $reserve = contourReserve($this->account->id, $reserveKey);
    $reserve->assertOk();
    $id = $reserve->json('data.result.reservation_id');
    contourWire('status', (string) Str::uuid7(), ['reservation_id' => $id])->assertOk()->assertJsonPath('data.result.state', 'reserved');
    contourWire('renew', (string) Str::uuid7(), ['reservation_id' => $id, 'lease_seconds' => 900])->assertOk();
    $capture = contourWire('capture', $captureKey, ['reservation_id' => $id, 'amount' => ['minor_units' => 25000, 'unit' => 'XCR']]);
    $capture->assertOk()->assertJsonPath('data.result.state', 'captured');

    $row = Reservation::query()->sole();
    expect($row->operation_id)->toBe($reserveKey)->and($row->state)->toBe('captured')->and($row->captured_minor)->toBe(25000)
        ->and(strlen($row->request_hash))->toBe(64)
        ->and(DB::table('bil_wire_commands')->whereIn('operation_id', [$reserveKey, $captureKey])->count())->toBe(2)
        ->and(CreditEntry::query()->where('reference_type', SettleReservation::REFERENCE_TYPE)->where('reference_id', $id)->count())->toBe(1)
        ->and(contourBalance($this->account))->toBe('7.5000')
        ->and($this->provider->calls)->toBe(0);
    Http::assertNothingSent();
});

it('answers a retried reserve and capture from the stored key, refuses a changed input and writes no second effect', function (): void {
    $reserveKey = (string) Str::uuid7();
    $captureKey = (string) Str::uuid7();
    $first = contourReserve($this->account->id, $reserveKey);
    $id = $first->json('data.result.reservation_id');
    $body = ['reservation_id' => $id, 'amount' => ['minor_units' => 25000, 'unit' => 'XCR']];
    $captured = contourWire('capture', $captureKey, $body);
    $captured->assertOk();

    contourReserve($this->account->id, $reserveKey)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
    contourWire('capture', $captureKey, $body)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($captured->json());
    contourReserve($this->account->id, $reserveKey, 40000)->assertStatus(409);
    contourWire('capture', $captureKey, ['reservation_id' => $id, 'amount' => ['minor_units' => 20000, 'unit' => 'XCR']])->assertStatus(409);

    expect(Reservation::query()->count())->toBe(1)->and(Reservation::query()->sole()->captured_minor)->toBe(25000)
        ->and(DB::table('bil_wire_commands')->count())->toBe(2)
        ->and(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1)
        ->and(contourBalance($this->account))->toBe('7.5000')
        ->and($this->provider->calls)->toBe(0);
    Http::assertNothingSent();
});

it('leaves the reservation and ledger unchanged when capture or release is refused', function (): void {
    $id = contourReserve($this->account->id, (string) Str::uuid7())->json('data.result.reservation_id');
    $overKey = (string) Str::uuid7();

    contourWire('capture', $overKey, ['reservation_id' => $id, 'amount' => ['minor_units' => 30001, 'unit' => 'XCR']])->assertStatus(409);
    contourWire('capture', (string) Str::uuid7(), ['reservation_id' => $id, 'amount' => ['minor_units' => 100, 'unit' => 'RUB']])->assertStatus(422);
    expect(Reservation::query()->sole()->state)->toBe('reserved')
        ->and(CreditEntry::query()->count())->toBe(0)
        ->and(contourBalance($this->account))->toBe('10.0000');

    contourWire('release', (string) Str::uuid7(), ['reservation_id' => $id])->assertOk()->assertJsonPath('data.result.state', 'released');
    contourWire('capture', (string) Str::uuid7(), ['reservation_id' => $id, 'amount' => ['minor_units' => 100, 'unit' => 'XCR']])->assertStatus(409);
    expect(Reservation::query()->sole()->state)->toBe('released')
        ->and(CreditEntry::query()->count())->toBe(0)
        ->and(contourBalance($this->account))->toBe('10.0000')
        ->and($this->provider->calls)->toBe(0);
    Http::assertNothingSent();
});

it('keeps an expired lease as held custody until the outcome is known and then settles it once', function (): void {
    $id = contourReserve($this->account->id, (string) Str::uuid7(), 100000)->json('data.result.reservation_id');
    $this->travel(301)->seconds();

    contourWire('status', (string) Str::uuid7(), ['reservation_id' => $id])->assertOk()->assertJsonPath('data.result.state', 'expired');
    contourWire('renew', (string) Str::uuid7(), ['reservation_id' => $id, 'lease_seconds' => 900])->assertStatus(409);
    // The lease expiry is not an outcome: the hold is neither released nor spent, and the funds stay blocked.
    expect(Reservation::query()->sole()->state)->toBe('reserved')->and(CreditEntry::query()->count())->toBe(0)
        ->and(contourReserve($this->account->id, (string) Str::uuid7(), 1)->status())->toBe(409);

    $key = (string) Str::uuid7();
    $body = ['reservation_id' => $id, 'amount' => ['minor_units' => 40000, 'unit' => 'XCR']];
    contourWire('capture', $key, $body)->assertOk()->assertJsonPath('data.result.state', 'captured');
    contourWire('capture', $key, $body)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1)
        ->and(contourBalance($this->account))->toBe('6.0000')
        ->and($this->provider->calls)->toBe(0);
    Http::assertNothingSent();
});
