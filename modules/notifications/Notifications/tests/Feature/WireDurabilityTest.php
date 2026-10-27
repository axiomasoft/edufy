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
use Notifications\Application\Categories\SynchronizeCategoryCatalog;
use Notifications\Application\Delivery\ExternalDeliveryProvider;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Domain\Models\NotificationExternalIntent as LocalCommandEffect;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    app(SynchronizeCategoryCatalog::class)->synchronize();
    config()->set('notifications.wire.credentials', [['caller' => 'school', 'sha256' => hash('sha256', 'notifications-durable-wire-bearer-0000000001'),
        'testing' => true, 'operations' => ['notifications.intents.submit']]]);
    notificationsDurableReset();
    OwnerRuntimeFixture::connect();
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('notifications_runtime');
    $contacts = Mockery::mock(ContactDirectory::class);
    $contacts->shouldNotReceive('resolve');
    app()->instance(ContactDirectory::class, $contacts);
    $provider = Mockery::mock(ExternalDeliveryProvider::class);
    $provider->shouldNotReceive('submit', 'status');
    app()->instance(ExternalDeliveryProvider::class, $provider);
    $this->command = ['operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
        'actor_credential' => null, 'scope' => ['type' => 'school', 'owner' => 'notifications', 'id' => (string) Str::uuid7(), 'purpose' => 'intents.submit'], 'reason' => null, 'payload' => ['category' => 'grades', 'audience_ref' => 'durable-audience', 'visibility_revision' => 1, 'purpose' => 'mark.published', 'purpose_version' => 1, 'recipient_ids' => ['01920000-0000-7000-8000-0000000000b1'], 'delivery_key' => 'durable:'.Str::uuid7(), 'sensitive' => false, 'authorization_allowed' => true], 'expected_revision' => null];
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

function notificationsDurableReset(?IdempotencyRegistry $registry = null): void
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

function notificationsDurableWire(?array $body = null): TestResponse
{
    return test()->withToken('notifications-durable-wire-bearer-0000000001')->postJson('/internal/v1/intents/submit', $body ?? test()->command);
}

function notificationsDurableEffects(): int
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), fn () => LocalCommandEffect::query()->count());
}

it('retains the owner command after a new kernel and connection and refuses changed input', function (): void {
    $first = notificationsDurableWire();
    $first->assertStatus(202);
    DB::purge('pgsql');
    notificationsDurableReset();
    $replay = notificationsDurableWire();
    $replay->assertStatus(202)->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect($replay->json())->toEqual($first->json())->and(notificationsDurableEffects())->toBe(1)
        ->and(DB::table('ntf_wire_commands')->count())->toBe(1);
    $changed = $this->command;
    $changed['payload']['visibility_revision'] = 2;
    notificationsDurableWire($changed)->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
    $retention = DB::selectOne('SELECT extract(epoch FROM retain_until - created_at) AS seconds FROM ntf_wire_commands');
    expect((float) $retention->seconds)->toBeGreaterThanOrEqual(30 * 86400);
});

it('rolls back all local command effects when the durable outcome cannot be written', function (): void {
    DB::connection('fixture_admin')->statement('ALTER TABLE ntf_wire_commands ADD CONSTRAINT fail_command_outcome CHECK (false)');
    try {
        notificationsDurableWire()->assertStatus(503);
        expect(notificationsDurableEffects())->toBe(0)->and(DB::table('notification_external_authorizations')->count())->toBe(0)
            ->and(DB::table('ntf_wire_commands')->count())->toBe(0);
    } finally {
        DB::connection('fixture_admin')->statement('ALTER TABLE ntf_wire_commands DROP CONSTRAINT fail_command_outcome');
    }
    notificationsDurableWire()->assertStatus(202);
    expect(notificationsDurableEffects())->toBe(1)->and(DB::table('ntf_wire_commands')->count())->toBe(1);
});

it('recovers a lost commit acknowledgement without repeating the owning effect', function (): void {
    $registry = new PostgresIdempotencyRegistry(query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
        inTransaction: static fn (): bool => DB::transactionLevel() > 0,
        transaction: static function (callable $dispatch): never {
            DB::transaction($dispatch);
            throw new RuntimeException('Simulated lost owner commit acknowledgement.');
        }, table: 'ntf_wire_commands', owner: 'notifications');
    notificationsDurableReset($registry);
    notificationsDurableWire()->assertStatus(503)->assertJsonPath('outcome', 'unknown');
    expect(notificationsDurableEffects())->toBe(1)->and(DB::table('ntf_wire_commands')->count())->toBe(1);
    DB::purge('pgsql');
    notificationsDurableReset();
    notificationsDurableWire()->assertStatus(202)->assertHeader('Edufy-Idempotent-Replay', 'true');
    expect(notificationsDurableEffects())->toBe(1)->and(DB::table('ntf_wire_commands')->count())->toBe(1);
});
