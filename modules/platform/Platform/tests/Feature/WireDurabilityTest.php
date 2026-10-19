<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Platform\Domain\Models\ErasureRequest as LocalCommandEffect;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    config()->set('platform.wire.credentials', [['caller' => 'school', 'sha256' => hash('sha256', 'platform-durable-wire-bearer-0000000001'),
        'testing' => true, 'operations' => ['platform.lifecycle.submit']]]);
    platformDurableReset();
    OwnerRuntimeFixture::connect();
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('platform_runtime');
    $this->command = ['operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
        'actor_credential' => null, 'scope' => ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'lifecycle.submit'], 'reason' => null, 'payload' => ['request_type' => 'erasure', 'subject_id' => (string) Str::uuid7()], 'expected_revision' => null];
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

function platformDurableReset(?IdempotencyRegistry $registry = null): void
{
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(IdempotencyRegistry::class);
    if ($registry !== null) {
        app()->instance(IdempotencyRegistry::class, $registry);
    }
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

function platformDurableWire(?array $body = null): TestResponse
{
    return test()->withToken('platform-durable-wire-bearer-0000000001')->postJson('/internal/v1/lifecycle/submit', $body ?? test()->command);
}

function platformDurableEffects(): int
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), fn () => LocalCommandEffect::query()->count());
}

it('retains the owner command after a new kernel and connection and refuses changed input', function (): void {
    $first = platformDurableWire();
    $first->assertStatus(202);
    DB::purge('pgsql');
    platformDurableReset();
    $replay = platformDurableWire();
    $replay->assertStatus(202)->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect($replay->json())->toEqual($first->json())->and(platformDurableEffects())->toBe(1)
        ->and(DB::table('platform_wire_commands')->count())->toBe(1);
    $changed = $this->command;
    $changed['payload']['subject_id'] = (string) Str::uuid7();
    platformDurableWire($changed)->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
    $retention = DB::selectOne('SELECT extract(epoch FROM retain_until - created_at) AS seconds FROM platform_wire_commands');
    expect((float) $retention->seconds)->toBeGreaterThanOrEqual(7 * 86400);
});

it('rolls back all local command effects when the durable outcome cannot be written', function (): void {
    DB::connection('fixture_admin')->statement('ALTER TABLE platform_wire_commands ADD CONSTRAINT fail_command_outcome CHECK (false)');
    try {
        platformDurableWire()->assertStatus(503);
        expect(platformDurableEffects())->toBe(0)->and(DB::table('lifecycle_operations')->count())->toBe(0)
            ->and(DB::table('platform_wire_commands')->count())->toBe(0);
    } finally {
        DB::connection('fixture_admin')->statement('ALTER TABLE platform_wire_commands DROP CONSTRAINT fail_command_outcome');
    }
    platformDurableWire()->assertStatus(202);
    expect(platformDurableEffects())->toBe(1)->and(DB::table('platform_wire_commands')->count())->toBe(1);
});

it('recovers a lost commit acknowledgement without repeating the owning effect', function (): void {
    $registry = new PostgresIdempotencyRegistry(query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
        inTransaction: static fn (): bool => DB::transactionLevel() > 0,
        transaction: static function (callable $dispatch): never {
            DB::transaction($dispatch);
            throw new RuntimeException('Simulated lost owner commit acknowledgement.');
        }, table: 'platform_wire_commands', owner: 'platform');
    platformDurableReset($registry);
    platformDurableWire()->assertStatus(503)->assertJsonPath('outcome', 'unknown');
    expect(platformDurableEffects())->toBe(1)->and(DB::table('platform_wire_commands')->count())->toBe(1);
    DB::purge('pgsql');
    platformDurableReset();
    platformDurableWire()->assertStatus(202)->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(platformDurableEffects())->toBe(1)->and(DB::table('platform_wire_commands')->count())->toBe(1);
});
