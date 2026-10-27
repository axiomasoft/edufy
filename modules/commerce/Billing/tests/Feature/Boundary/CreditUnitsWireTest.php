<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(ServiceTestCase::class, CommittedDatabase::class);

const BILLING_CREDIT_UNIT_BEARER = 'commerce-u1-credit-unit-credential-000001';

beforeEach(function (): void {
    BillingPolicy::forPlatform();
    config()->set('commerce.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', BILLING_CREDIT_UNIT_BEARER), 'testing' => true,
        'operations' => ['commerce.reservations.reserve', 'commerce.reservations.capture', 'commerce.reservations.release', 'commerce.reservations.status']]]);
    app()->forgetInstance(WireKernel::class);
    $this->account = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CreditAccount::factory()->create(['balance' => '10.0000']));
});

function billingCreditWire(string $verb, array $payload, ?string $operationId = null): TestResponse
{
    return test()->withToken(BILLING_CREDIT_UNIT_BEARER)->postJson('/internal/v1/reservations/'.$verb, [
        'operation_id' => $operationId ?? (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
        'actor_credential' => null, 'reason' => null, 'expected_revision' => null,
        'scope' => ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.'.$verb], 'payload' => $payload,
    ]);
}

function billingCreditReserve(string $unit = 'credit', ?string $operation = null): TestResponse
{
    return billingCreditWire('reserve', ['account_ref' => test()->account->id, 'amount' => ['minor_units' => 10000, 'unit' => $unit],
        'purpose' => 'ai.run', 'lease_seconds' => 300], $operation);
}

function billingCreditRegistry(?Closure $transaction = null): void
{
    app()->instance(IdempotencyRegistry::class, new PostgresIdempotencyRegistry(
        query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
        inTransaction: static fn (): bool => DB::transactionLevel() > 0,
        transaction: $transaction ?? static fn (callable $operation) => DB::transaction($operation), table: 'bil_wire_commands', owner: 'commerce',
    ));
    app()->forgetInstance(WireKernel::class);
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

it('captures canonical integer credit units once at scale 10000 and preserves immutable replay inputs', function (): void {
    $reserveOperation = (string) Str::uuid7();
    $id = billingCreditReserve(operation: $reserveOperation)->assertOk()->json('data.result.reservation_id');
    billingCreditReserve(operation: $reserveOperation)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    billingCreditReserve('XCR', $reserveOperation)->assertStatus(409);
    $captureOperation = (string) Str::uuid7();
    $payload = ['reservation_id' => $id, 'amount' => ['minor_units' => 1, 'unit' => 'credit']];
    $first = billingCreditWire('capture', $payload, $captureOperation)->assertOk();
    billingCreditRegistry();
    billingCreditWire('capture', $payload, $captureOperation)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
    expect(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1)
        ->and(CreditEntry::query()->where('reference_id', $id)->sole()->delta)->toBe('-0.0001')
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->fresh()->balance))->toBe('9.9999');
    billingCreditWire('capture', ['reservation_id' => $id, 'amount' => ['minor_units' => 2, 'unit' => 'credit']], $captureOperation)->assertStatus(409);
    billingCreditWire('release', ['reservation_id' => $id])->assertStatus(409);
    billingCreditReserve('XCR')->assertOk();
});

it('keeps custody after unknown capture and reconciles the same operation without another debit', function (): void {
    $id = billingCreditReserve()->assertOk()->json('data.result.reservation_id');
    $operation = (string) Str::uuid7();
    $payload = ['reservation_id' => $id, 'amount' => ['minor_units' => 2345, 'unit' => 'credit']];
    billingCreditRegistry(static function (callable $apply): never {
        DB::transaction($apply);
        throw new RuntimeException('Lost SQL commit acknowledgment.');
    });
    billingCreditWire('capture', $payload, $operation)->assertStatus(503)->assertJsonPath('outcome', 'unknown');
    expect(Reservation::query()->findOrFail($id)->state)->toBe('captured');
    billingCreditRegistry();
    billingCreditWire('status', ['reservation_id' => $id])->assertOk()->assertJsonPath('data.result.state', 'captured');
    billingCreditWire('capture', $payload, $operation)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1)
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->fresh()->balance))->toBe('9.7655');
});

it('rolls back capture ledger and receipt together when commit fails and retains the hold', function (): void {
    $id = billingCreditReserve()->assertOk()->json('data.result.reservation_id');
    $operation = (string) Str::uuid7();
    $payload = ['reservation_id' => $id, 'amount' => ['minor_units' => 2345, 'unit' => 'credit']];
    billingCreditRegistry(static fn (callable $apply) => DB::transaction(static function () use ($apply): never {
        $apply();
        throw new RuntimeException('Commit refused.');
    }));
    billingCreditWire('capture', $payload, $operation)->assertStatus(503);
    expect(Reservation::query()->findOrFail($id)->state)->toBe('reserved')
        ->and(CreditEntry::query()->where('reference_id', $id)->count())->toBe(0)
        ->and(DB::table('bil_wire_commands')->where('operation_id', $operation)->count())->toBe(0)
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->fresh()->balance))->toBe('10.0000');
    billingCreditRegistry();
    billingCreditWire('capture', $payload, $operation)->assertOk();
    expect(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1);
});

it('refuses foreign or fractional credit amounts before creating custody', function (mixed $minor, string $unit): void {
    billingCreditWire('reserve', ['account_ref' => $this->account->id, 'amount' => ['minor_units' => $minor, 'unit' => $unit],
        'purpose' => 'ai.run', 'lease_seconds' => 300])->assertUnprocessable();
    expect(Reservation::query()->count())->toBe(0)->and(CreditEntry::query()->count())->toBe(0);
})->with([[1, 'RUB'], [1, 'USD'], [0, 'credit'], [-1, 'credit'], [0.5, 'credit'], ['1', 'credit']]);
