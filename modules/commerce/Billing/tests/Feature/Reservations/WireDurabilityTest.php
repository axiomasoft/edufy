<?php

declare(strict_types=1);

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Application\Reservations\ReservationRejected;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Application\Reservations\SettleReservation;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\OverdueInvoiceChecker;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(ServiceTestCase::class, CommittedDatabase::class);

const DURABLE_WIRE_BEARER = 'commerce-durable-wire-credential-00000001';

beforeEach(function (): void {
    $this->assertTrue(function_exists('bcmul'), 'Billing reserves require ext-bcmath. Run this suite with edufy/tools:local built from docker/php/Dockerfile.');
    BillingPolicy::forPlatform();
    config()->set('commerce.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', DURABLE_WIRE_BEARER), 'testing' => true,
        'operations' => ['commerce.reservations.reserve', 'commerce.reservations.capture', 'commerce.reservations.release', 'commerce.reservations.renew']]]);
    app()->forgetInstance(WireKernel::class);
    $this->account = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CreditAccount::factory()->create(['balance' => '10.0000']));
});

afterEach(function (): void {
    $this->travelBack();
    OwnerRuntimeFixture::restore();
});

function durableRuntime(): void
{
    OwnerRuntimeFixture::connect();
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('commerce_runtime');
}

function durableWire(string $operationId, string $verb, array $payload): TestResponse
{
    return test()->withToken(DURABLE_WIRE_BEARER)->postJson('/internal/v1/reservations/'.$verb, [
        'operation_id' => $operationId, 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.'.$verb],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

function durableReserve(string $accountId, ?string $operationId = null, int $minor = 30000): TestResponse
{
    return durableWire($operationId ?? (string) Str::uuid7(), 'reserve', ['account_ref' => $accountId,
        'amount' => ['minor_units' => $minor, 'unit' => 'XCR'], 'purpose' => 'ai.run', 'lease_seconds' => 300]);
}

function durableRegistry(?Closure $transaction = null): PostgresIdempotencyRegistry
{
    return new PostgresIdempotencyRegistry(query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
        inTransaction: static fn (): bool => DB::transactionLevel() > 0,
        transaction: $transaction ?? static fn (callable $operation) => DB::transaction($operation), table: 'bil_wire_commands', owner: 'commerce');
}

function resetDurableKernel(?IdempotencyRegistry $registry = null): void
{
    app()->forgetInstance(WireKernel::class);
    app()->instance(IdempotencyRegistry::class, $registry ?? durableRegistry());
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

it('retains the command across a new kernel and connection and refuses a changed body', function (): void {
    durableRuntime();
    $operation = (string) Str::uuid7();
    $first = durableReserve($this->account->id, $operation);
    $first->assertOk();
    DB::purge();
    resetDurableKernel();
    $replay = durableReserve($this->account->id, $operation);
    $replay->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect($replay->json())->toEqual($first->json());
    durableReserve($this->account->id, $operation, 40000)->assertStatus(409);
    expect(DB::table('bil_wire_commands')->count())->toBe(1)->and(Reservation::query()->count())->toBe(1);
    $retention = DB::selectOne('SELECT extract(epoch FROM retain_until - created_at) AS seconds FROM bil_wire_commands');
    expect((float) $retention->seconds)->toBeGreaterThanOrEqual(7 * 86400);
});

it('applies overdue admission only to the exact Billing holder and overdue status at runtime', function (string $holderMatch, bool $blocked): void {
    // An issued invoice is a committed owning fixture; only the named overdue edge changes its status.
    $invoice = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => Invoice::factory()->create([
        'customer_type' => $holderMatch === 'other_type' ? 'other_holder_type' : $this->account->holder_type,
        'customer_id' => $holderMatch === 'other_id' ? (string) Str::uuid7() : $this->account->holder_id,
        'status' => InvoiceStatus::Issued, 'issued_at' => now()->subDays(2), 'due_at' => now()->subDay(),
    ]));
    durableRuntime();
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($invoice, $blocked): void {
        app(SettingsPort::class)->put('billing.overdue_policy', 'platform', null, 'block_new_ai');
        $before = app(GateMetrics::class)->dailyDenials();
        expect(app(OverdueInvoiceChecker::class)->blocksNewAi($this->account->id))->toBeFalse();
        durableReserve($this->account->id)->assertOk();
        app(StateMachinePort::class)->fire(edge: 'invoice.overdue', subjectType: 'invoice', subjectId: $invoice->id);
        expect($invoice->fresh()->status)->toBe(InvoiceStatus::Overdue);
        expect(app(OverdueInvoiceChecker::class)->blocksNewAi($this->account->id))->toBe($blocked);
        $response = durableReserve($this->account->id);
        if ($blocked) {
            $response->assertStatus(409)->assertJsonPath('details.0.reason', 'commerce.overdue_invoice');
        } else {
            $response->assertOk();
        }
        expect(Reservation::query()->count())->toBe($blocked ? 1 : 2)
            ->and(CreditEntry::query()->count())->toBe(0)
            ->and($this->account->fresh()->balance)->toBe('10.0000')
            ->and(app(GateMetrics::class)->dailyDenials() - $before)->toBe($blocked ? 1 : 0);
    });
})->with(['same holder' => ['same', true], 'other holder id' => ['other_id', false], 'same id other type' => ['other_type', false]]);

it('replays the exact reserve after policy changes and expiry without another denial or financial effect', function (): void {
    $invoice = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => Invoice::factory()->create([
        'customer_type' => $this->account->holder_type, 'customer_id' => $this->account->holder_id,
        'status' => InvoiceStatus::Issued, 'issued_at' => now()->subDays(2), 'due_at' => now()->subDay(),
    ]));
    durableRuntime();
    $operation = (string) Str::uuid7();
    $first = durableReserve($this->account->id, $operation);
    $first->assertOk();
    $row = Reservation::query()->sole();
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($invoice): void {
        app(StateMachinePort::class)->fire(edge: 'invoice.overdue', subjectType: 'invoice', subjectId: $invoice->id);
        app(SettingsPort::class)->put('billing.overdue_policy', 'platform', null, 'block_new_ai');
    });
    $before = app(GateMetrics::class)->dailyDenials();
    $this->travel(301)->seconds();
    DB::purge();
    resetDurableKernel();
    durableReserve($this->account->id, $operation)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($row, $operation): void {
        // Also exercise the Application replay independent of the retained wire command response.
        $replay = app(ReserveCredits::class)->reserve('ai', $operation, $row->request_hash, $this->account->id, 30000, 'ai.run', 300);
        expect($replay['replayed'])->toBeTrue()->and($replay['reservation']->id)->toBe($row->id)
            ->and(app(SettleReservation::class)->status('ai', $row->id)->state)->toBe('expired');
        try {
            app(ReserveCredits::class)->reserve('ai', $operation, str_repeat('f', 64), $this->account->id, 40000, 'ai.run', 300);
            test()->fail('A changed request hash replayed the original reserve.');
        } catch (ReservationRejected $error) {
            expect($error->idempotency)->toBeTrue()->and($error->reason)->toBe('commerce.operation_id_reused_with_different_body');
        }
    });
    durableReserve($this->account->id, $operation, 40000)->assertStatus(409);
    expect(app(GateMetrics::class)->dailyDenials())->toBe($before);
    $deniedOperation = (string) Str::uuid7();
    durableReserve($this->account->id, $deniedOperation)->assertStatus(409)->assertJsonPath('details.0.reason', 'commerce.overdue_invoice');
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SettingsPort::class)->put('billing.overdue_policy', 'platform', null, 'block_topup'));
    DB::purge();
    resetDurableKernel();
    durableReserve($this->account->id, $deniedOperation)->assertStatus(409)->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(app(GateMetrics::class)->dailyDenials())->toBe($before + 1);
    durableReserve($this->account->id, minor: 70000)->assertOk();
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($row): void {
        expect($this->account->fresh()->balance)->toBe('10.0000')->and($row->fresh()->state)->toBe('reserved');
    });
    expect((int) Reservation::query()->whereIn('state', ['reserved', 'expired'])->sum('amount_minor'))->toBe(100000)
        ->and(CreditEntry::query()->count())->toBe(0);
});

it('counts missing-account and insufficient-credit refusals once per executed command without financial effects', function (): void {
    durableRuntime();
    $before = app(GateMetrics::class)->dailyDenials();
    durableReserve((string) Str::uuid7())->assertStatus(404)->assertJsonPath('details.0.reason', 'commerce.account_not_found');
    $operation = (string) Str::uuid7();
    durableReserve($this->account->id, $operation, 100001)->assertStatus(409)->assertJsonPath('details.0.reason', 'commerce.insufficient_credits');
    DB::purge();
    resetDurableKernel();
    durableReserve($this->account->id, $operation, 100001)->assertStatus(409)->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(app(GateMetrics::class)->dailyDenials() - $before)->toBe(2)
        ->and(Reservation::query()->count())->toBe(0)->and(CreditEntry::query()->count())->toBe(0);
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        expect($this->account->fresh()->balance)->toBe('10.0000');
    });
});

it('replays renewal after restart without extending its lease again', function (): void {
    durableRuntime();
    $id = durableReserve($this->account->id)->assertOk()->json('data.result.reservation_id');
    $operation = (string) Str::uuid7();
    $this->travel(1)->minutes();
    $first = durableWire($operation, 'renew', ['reservation_id' => $id, 'lease_seconds' => 600]);
    $first->assertOk();
    $this->travel(1)->minutes();
    resetDurableKernel();
    $replay = durableWire($operation, 'renew', ['reservation_id' => $id, 'lease_seconds' => 600]);
    $replay->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect($replay->json())->toEqual($first->json())->and(Reservation::query()->findOrFail($id)->revision)->toBe(2);
});

it('rolls back capture and ledger when the command outcome cannot commit', function (): void {
    durableRuntime();
    $id = durableReserve($this->account->id)->assertOk()->json('data.result.reservation_id');
    $operation = (string) Str::uuid7();
    DB::connection('fixture_admin')->statement("ALTER TABLE bil_wire_commands ADD CONSTRAINT fail_receipt CHECK (operation_id <> '{$operation}')");
    $body = ['reservation_id' => $id, 'amount' => ['minor_units' => 25000, 'unit' => 'XCR']];
    $failed = durableWire($operation, 'capture', $body);
    $failed->assertStatus(503);
    expect(Reservation::query()->findOrFail($id)->state)->toBe('reserved')
        ->and(CreditEntry::query()->where('reference_id', $id)->count())->toBe(0)
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->fresh()->balance))->toBe('10.0000')
        ->and(DB::table('bil_wire_commands')->where('operation_id', $operation)->count())->toBe(0);
    DB::connection('fixture_admin')->statement('ALTER TABLE bil_wire_commands DROP CONSTRAINT fail_receipt');
    durableWire($operation, 'capture', $body)->assertOk();
    expect(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1)
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->fresh()->balance))->toBe('7.5000');
});

it('recovers a lost commit acknowledgment from the durable outcome without another debit', function (): void {
    durableRuntime();
    $id = durableReserve($this->account->id)->assertOk()->json('data.result.reservation_id');
    $operation = (string) Str::uuid7();
    $body = ['reservation_id' => $id, 'amount' => ['minor_units' => 25000, 'unit' => 'XCR']];
    resetDurableKernel(durableRegistry(static function (callable $operation): never {
        DB::transaction($operation);
        throw new RuntimeException('Simulated lost commit acknowledgment.');
    }));
    durableWire($operation, 'capture', $body)->assertStatus(503)->assertJsonPath('outcome', 'unknown');
    expect(Reservation::query()->findOrFail($id)->state)->toBe('captured');
    DB::purge();
    resetDurableKernel();
    durableWire($operation, 'capture', $body)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1)
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->fresh()->balance))->toBe('7.5000')
        ->and(DB::table('bil_wire_commands')->where('operation_id', $operation)->count())->toBe(1);
});

it('recovers after a worker is killed between SQL commit and its response', function (): void {
    durableRuntime();
    expect(function_exists('pcntl_fork'))->toBeTrue();
    $id = durableReserve($this->account->id)->assertOk()->json('data.result.reservation_id');
    $operation = (string) Str::uuid7();
    $body = ['reservation_id' => $id, 'amount' => ['minor_units' => 25000, 'unit' => 'XCR']];
    // Each process must open its own PostgreSQL sessions, including any fixture connections.
    foreach (array_keys(DB::getConnections()) as $name) {
        DB::disconnect($name);
    }
    $pid = pcntl_fork();
    if ($pid === 0) {
        // SIGALRM distinguishes a stalled worker from the expected post-commit SIGKILL.
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_alarm(10);
        try {
            resetDurableKernel(durableRegistry(static function (callable $operation): never {
                DB::transaction($operation);
                posix_kill(getmypid(), SIGKILL);
                throw new RuntimeException('Worker kill failed.');
            }));
            durableWire($operation, 'capture', $body);
        } catch (Throwable $error) {
            fwrite(STDERR, 'Capture worker failed: '.$error::class."\n");
        }
        exit(12);
    }
    expect($pid)->toBeGreaterThan(0);
    do {
        $waited = pcntl_waitpid($pid, $status);
    } while ($waited === -1 && pcntl_get_last_error() === PCNTL_EINTR);
    expect($waited)->toBe($pid);
    expect(pcntl_wifsignaled($status))->toBeTrue()->and(pcntl_wtermsig($status))->toBe(SIGKILL);
    DB::purge();
    resetDurableKernel();
    durableWire($operation, 'capture', $body)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1)
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->fresh()->balance))->toBe('7.5000');
});

it('fast-fails during capture and recovers after the holder finishes', function (bool $commit): void {
    durableRuntime();
    $id = durableReserve($this->account->id)->assertOk()->json('data.result.reservation_id');
    $operation = (string) Str::uuid7();
    $body = ['reservation_id' => $id, 'amount' => ['minor_units' => 25000, 'unit' => 'XCR']];
    $original = DB::getDefaultConnection();
    // A resolved connection's config includes its name. Eloquent uses that name for saves on hydrated rows.
    config()->set('database.connections.capture_contender', config('database.connections.'.$original));
    $holder = DB::connection();
    $holder->beginTransaction();
    try {
        // The outer transaction holds both the real capture effect and its command lock.
        durableWire($operation, 'capture', $body)->assertOk();
        DB::setDefaultConnection('capture_contender');
        DB::statement("SET lock_timeout = '1s'");
        expect(Reservation::query()->findOrFail($id)->getConnectionName())->toBe('capture_contender');
        $start = hrtime(true);
        $busy = durableWire($operation, 'capture', $body);
        expect(hrtime(true) - $start)->toBeLessThan(250_000_000);
        $busy->assertStatus(409)->assertHeader('Retry-After', '1')->assertJsonPath('code', 'conflict')->assertJsonPath('details.0.reason', 'command_in_progress')
            ->assertJsonPath('retryable', true)->assertJsonPath('outcome', 'unknown');
        expect(DB::transactionLevel())->toBe(0)
            ->and(DB::table('bil_wire_commands')->where('operation_id', $operation)->count())->toBe(0)
            ->and(CreditEntry::query()->where('reference_id', $id)->count())->toBe(0);
        if ($commit) {
            $holder->commit();
        } else {
            $holder->rollBack();
            durableWire($operation, 'capture', $body)->assertOk()->assertHeaderMissing('Edufy-Idempotent-Replay');
        }
        durableWire($operation, 'capture', $body)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
        expect(DB::table('bil_wire_commands')->where('operation_id', $operation)->count())->toBe(1)
            ->and(CreditEntry::query()->where('reference_id', $id)->count())->toBe(1)
            ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->account->fresh()->balance))->toBe('7.5000');
    } finally {
        DB::setDefaultConnection($original);
        if ($holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        DB::purge('capture_contender');
    }
})->with(['committed capture' => [true], 'aborted capture' => [false]]);

it('preserves used command custody on downgrade and round trips an empty store', function (): void {
    $root = dirname((new ReflectionClass(Reservation::class))->getFileName(), 4);
    $migration = require $root.'/database/migrations/2026_10_16_190000_create_bil_wire_commands.php';
    $migration->down();
    $migration->up();
    expect(DB::table('bil_wire_commands')->count())->toBe(0);
    (require $root.'/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php')->up();
    durableRuntime();
    app()->forgetInstance(WireKernel::class);
    durableReserve($this->account->id)->assertOk();
    OwnerRuntimeFixture::restore();
    try {
        $migration->down();
        test()->fail('Used command custody was discarded.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0] ?? null)->toBe('23514');
    }
    expect(DB::table('bil_wire_commands')->count())->toBe(1);
});
