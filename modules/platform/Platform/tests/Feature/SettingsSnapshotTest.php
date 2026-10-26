<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Infrastructure\Audit\AuditProjector;
use Platform\Infrastructure\Outbox\OutboxWriter;

const SNAPSHOT_BEARER = 'platform-school-bearer-secret-32b';

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    // The ServiceTestCase SQL hook has already used the RefreshDatabase wrapper; reopen only this file's
    // wrapper at RR before seeding, restoring the canonical-reference fixture that rollback discards.
    DB::rollBack(0);
    DB::beginTransaction();
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    CanonicalReferenceDouble::accept();
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    config()->set('platform.wire.credentials', [[
        'caller' => 'school',
        'sha256' => hash('sha256', SNAPSHOT_BEARER),
        'operations' => ['platform.settings.snapshot', 'platform.settings.snapshot_v2'],
        'testing' => true,
    ]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

it('rejects a null scope id before sql and does not treat it as platform', function (): void {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot', snapshotEnvelope([
        'keys' => ['privacy.att_retention_days'],
        'scope_type' => 'school',
        'scope_id' => null,
    ]));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($response->status())->toBe(422)
        ->and(collect($queries)->contains(fn (array $query): bool => str_contains(strtolower($query['query']), 'set_values')))->toBeFalse();
});

it('returns effective values after the floor and keeps the version stable', function (): void {
    $school = (string) Str::uuid();
    $country = (string) Str::uuid();
    DB::table('set_scope_ancestry')->insert([
        'id' => (string) Str::uuid(),
        'child_level' => 'school',
        'child_id' => $school,
        'parent_level' => 'country',
        'parent_id' => $country,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $tenant = app(TenantContext::class);
    $settings = app(SettingsPort::class);
    $settings->registerScope('country', fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || $id === $country);
    $tenant->runFor(TenantKey::platform(), function () use ($country, $settings): void {
        $settings->put(key: 'privacy.att_retention_floor_days', level: 'country', scopeId: $country, value: 800);
        expect(fn () => $settings->put(key: 'privacy.att_retention_days', level: 'country', scopeId: $country, value: 300))
            ->toThrow(ValidationException::class);
    });

    $first = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot', snapshotEnvelope([
        'keys' => ['privacy.att_retention_days'],
        'scope_type' => 'school',
        'scope_id' => $school,
    ]));
    $again = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot', snapshotEnvelope([
        'keys' => ['privacy.att_retention_days'],
        'scope_type' => 'school',
        'scope_id' => $school,
    ], (string) Str::uuid()));

    expect($first->status())->toBe(200)
        ->and($first->json('data.result.values')['privacy.att_retention_days'])->toBe(800)
        ->and($first->json('data.result.version'))->toBe($again->json('data.result.version'))
        ->and($first->json('data.result.version'))->toBeGreaterThan(0);
});

it('serves complete keyset metadata on snapshot_v2 and keeps the v1 response shape unchanged', function (): void {
    SetDefinition::query()->where('key', 'privacy.att_retention_days')->update(['freshness' => 'strict']);
    $school = (string) Str::uuid();
    DB::table('set_scope_ancestry')->insert(['id' => (string) Str::uuid(), 'child_level' => 'school', 'child_id' => $school,
        'parent_level' => 'country', 'parent_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
    app(SettingsPort::class)->registerScope('country', fn (?string $id, ?string $schoolId, bool $platform): bool => true);
    $payload = ['keys' => ['privacy.att_retention_days', 'platform.unknown_snapshot_key'], 'scope_type' => 'school', 'scope_id' => $school];

    $v1 = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot', snapshotEnvelope($payload));
    $v2 = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot-v2', snapshotEnvelope($payload));

    expect($v1->status())->toBe(200, (string) $v1->getContent())
        ->and(array_keys($v1->json('data.result')))->toBe(['version', 'values'])
        ->and($v2->status())->toBe(200)
        ->and($v2->json('data.result.strict_keys'))->toBe(['privacy.att_retention_days'])
        ->and($v2->json('data.result.missing'))->toBe(['platform.unknown_snapshot_key'])
        ->and($v2->json('data.result.values'))->toBe($v1->json('data.result.values'))
        ->and($v2->json('data.result.values')['platform.unknown_snapshot_key'])->toBeNull()
        ->and($v2->json('data.result.keyset_hash'))->toBe(hash('sha256', json_encode([
            'platform.unknown_snapshot_key', 'privacy.att_retention_days',
        ], JSON_THROW_ON_ERROR)))
        ->and($v2->json('data.result.version'))->toBe($v1->json('data.result.version'));
});

it('denies a school scope inside an explicit platform key and a wrong school id', function (): void {
    $registry = app(SettingsScopeRegistry::class);
    $tenant = app(TenantContext::class);
    $school = (string) Str::uuid();
    $other = (string) Str::uuid();
    $tenant->runFor(TenantKey::platform(), function () use ($registry, $tenant): void {
        expect(fn () => $registry->authorize(level: 'school', scopeId: null, tenant: $tenant))->toThrow(LogicException::class);
        $registry->authorize(level: 'platform', scopeId: null, tenant: $tenant);
    });
    $tenant->runFor(new TenantKey('school', $school), function () use ($registry, $tenant, $other): void {
        expect(fn () => $registry->authorize(level: 'school', scopeId: $other, tenant: $tenant))->toThrow(LogicException::class);
        expect(fn () => $registry->authorize(level: 'platform', scopeId: null, tenant: $tenant))->toThrow(LogicException::class);
    });
});

it('closes a sensitive command when the local snapshot is missing, stale or an unknown version', function (): void {
    $store = app(PolicySnapshot::class);
    $school = (string) Str::uuid();
    expect(fn () => $store->assertCurrent('school', $school, 1))->toThrow(LogicException::class, 'отсутствует');
    $store->remember('school', $school, 3, ['privacy.att_retention_days' => 400], ['privacy.att_retention_days' => 400], freshSeconds: -30);
    expect(fn () => $store->assertCurrent('school', $school, 3))->toThrow(LogicException::class, 'устарел');
    DB::table('carrier_policy_snapshot')->where('scope_id', $school)->update(['fresh_until' => now()->addHour()]);
    expect(fn () => $store->assertCurrent('school', $school, 9))->toThrow(LogicException::class, 'неизвестн');
    expect(fn () => $store->putOverride('school', $school, 'privacy.att_retention_days', 100))->toThrow(LogicException::class, 'минимума');
    $store->putOverride('school', $school, 'privacy.att_retention_days', 500);
    expect(DB::table('carrier_policy_snapshot')->where('scope_id', $school)->count())->toBe(1);
});

it('rolls back the effect, the audit and the outbox together and keeps a committed audit while the projector is down', function (): void {
    Schema::create('policy_snapshot_effect', function (Blueprint $table): void {
        $table->uuid('id')->primary();
    });
    $registry = new class implements EventRegistry
    {
        public function all(): array
        {
            return [];
        }

        public function definition(string $name, int $version): array
        {
            return [
                'name' => $name, 'schema_version' => $version, 'owner_module' => 'platform', 'class' => PolicySnapshotProbeEvent::class,
                'payload_fields' => [], 'emitters' => [], 'subscribers' => [], 'cancellable' => false,
                'status' => 'active', 'deprecated_since' => null, 'replaced_by' => null,
            ];
        }

        public function validate(DomainEvent $event): array
        {
            return [];
        }

        public function subscriber(string $consumerKey): callable
        {
            return static function (): void {};
        }
    };
    $tenant = app(TenantContext::class);
    $writer = new OutboxWriter($registry, $tenant);
    $effect = (string) Str::uuid();
    $tenant->runFor(TenantKey::platform(), function () use ($tenant, $registry, $writer, $effect): void {
        DB::beginTransaction();
        DB::table('policy_snapshot_effect')->insert(['id' => $effect]);
        app(AuditPort::class)->write(new AuditRecord(action: 'policy_snapshot.effect', schoolId: null));
        $event = new PolicySnapshotProbeEvent($tenant, $registry, []);
        $writer->append($event);
        expect(DB::table('policy_snapshot_effect')->where('id', $effect)->count())->toBe(1)
            ->and(AuditLog::query()->where('action', 'policy_snapshot.effect')->count())->toBe(1)
            ->and(DomainEventOutbox::query()->whereKey($event->eventId)->count())->toBe(1)
            ->and(DB::table('audit_projection')->count())->toBe(0);
        DB::rollBack();
        expect(DB::table('policy_snapshot_effect')->count())->toBe(0)
            ->and(AuditLog::query()->where('action', 'policy_snapshot.effect')->count())->toBe(0)
            ->and(DomainEventOutbox::query()->count())->toBe(0);

        DB::beginTransaction();
        DB::table('policy_snapshot_effect')->insert(['id' => $effect]);
        app(AuditPort::class)->write(new AuditRecord(action: 'policy_snapshot.effect', schoolId: null));
        $kept = new PolicySnapshotProbeEvent($tenant, $registry, []);
        $writer->append($kept);
        DB::commit();
        expect(DB::table('audit_projection')->count())->toBe(0)
            ->and(AuditLog::query()->where('action', 'policy_snapshot.effect')->count())->toBe(1)
            ->and(DomainEventOutbox::query()->whereKey($kept->eventId)->count())->toBe(1);
    });
});

it('projects one audit event once and leaves the owner row when the projector is not running', function (): void {
    $event = (string) Str::uuid();
    $projector = app(AuditProjector::class);
    expect($projector->project($event, 'school', 'owner.audit.recorded', 'school', (string) Str::uuid(), ['n' => 1], now()->toIso8601String()))->toBeTrue()
        ->and($projector->project($event, 'school', 'owner.audit.recorded', 'school', (string) Str::uuid(), ['n' => 1], now()->toIso8601String()))->toBeFalse()
        ->and(DB::table('audit_projection')->where('event_id', $event)->count())->toBe(1);
});

final class PolicySnapshotProbeEvent extends DomainEvent
{
    public static function name(): string
    {
        return 'platform.policy_snapshot.probe';
    }
}

/** @param array<string, mixed> $payload */
function snapshotEnvelope(array $payload, ?string $operationId = null): array
{
    return [
        'operation_id' => $operationId ?? (string) Str::uuid(),
        'correlation_id' => (string) Str::uuid(),
        'causation_id' => null,
        'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'platform', 'id' => $payload['scope_id'], 'purpose' => 'settings.snapshot'],
        'reason' => null,
        'payload' => $payload,
    ];
}
