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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Platform\Application\Settings\SettingsCatalog;
use Platform\Application\Settings\SettingsResolver;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Infrastructure\Audit\AuditProjector;
use Platform\Infrastructure\Outbox\OutboxWriter;

use function Platform\Tests\Support\bindMovedSettingsRepository;

require_once __DIR__.'/../Support/SettingsBindings.php';

const SNAPSHOT_BEARER = 'platform-school-bearer-secret-32b';

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    // RefreshDatabase leaves a READ COMMITTED wrapper. Snapshot reads open their own REPEATABLE READ
    // transaction only when none is active, and retention guards reject settings writes in any other
    // isolation. Drop the wrapper, then clear rows a previous example committed.
    DB::rollBack(0);
    bindMovedSettingsRepository();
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

it('reads retention aliases from canonical overrides and tracks their deletion without creating definitions', function (): void {
    $key = 'privacy.ai_task_retention_days';
    $alias = 'retention.'.$key.'.days';
    $settings = app(SettingsPort::class);
    $tenant = app(TenantContext::class);
    $read = fn (string $requested): array => app(SettingsResolver::class)->snapshot([$requested]);

    $tenant->runFor(TenantKey::platform(), function () use ($key, $alias, $settings, $read): void {
        $definitions = DB::table('set_definitions')->count();
        $settings->put(key: $key, level: 'platform', scopeId: null, value: 120);
        $canonical = $read($key);
        $aliased = $read($alias);
        expect($aliased['values'])->toBe([$alias => 120, $key => 120])
            ->and($aliased['version'])->toBe($canonical['version'])
            ->and($aliased['missing'])->toBe([])
            ->and($aliased['keyset_hash'])->toBe(hash('sha256', json_encode([$alias], JSON_THROW_ON_ERROR)));
        expect(fn () => $settings->put(key: $alias, level: 'platform', scopeId: null, value: 150))
            ->toThrow(ModelNotFoundException::class);

        $settings->forget(key: $key, level: 'platform', scopeId: null);
        $forgotten = $read($alias);
        expect($forgotten['values'])->toBe([$alias => 90, $key => 90])
            ->and($forgotten['version'])->toBeGreaterThan($aliased['version'])
            ->and($forgotten['version'])->toBe($read($key)['version'])
            ->and(DB::table('set_definitions')->count())->toBe($definitions)
            ->and(DB::table('set_values')->where('definition_key', $alias)->whereNull('scope_id')->count())->toBe(0);
    });
});

it('serves retention aliases through both snapshot protocols with the canonical territorial floor', function (): void {
    $key = 'privacy.att_retention_days';
    $alias = 'retention.'.$key.'.days';
    $floorKey = 'privacy.att_retention_floor_days';
    SetDefinition::query()->where('key', $floorKey)->update(['freshness' => 'strict']);
    $school = (string) Str::uuid();
    $country = (string) Str::uuid();
    DB::table('set_scope_ancestry')->insert([
        'id' => (string) Str::uuid(), 'child_level' => 'school', 'child_id' => $school,
        'parent_level' => 'country', 'parent_id' => $country, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $settings = app(SettingsPort::class);
    $settings->registerScope('country', fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || $id === $country);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($settings, $country): void {
        $settings->put(key: 'privacy.att_retention_floor_days', level: 'country', scopeId: $country, value: 800);
    });
    $payload = ['keys' => [$alias], 'scope_type' => 'school', 'scope_id' => $school];
    $v1 = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot', snapshotEnvelope($payload));
    $v2 = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot-v2', snapshotEnvelope($payload));
    expect($v1->status())->toBe(200, (string) $v1->getContent())
        ->and(array_keys($v1->json('data.result')))->toBe(['version', 'values'])
        ->and($v2->status())->toBe(200, (string) $v2->getContent())
        ->and($v2->json('data.result.values'))->toBe([$alias => 800, $key => 800, $floorKey => 800])
        ->and($v2->json('data.result.strict_keys'))->toBe([$key, $floorKey, $alias])
        ->and($v2->json('data.result.values'))->toBe($v1->json('data.result.values'))
        ->and($v2->json('data.result.version'))->toBe($v1->json('data.result.version'));

    $data = $v2->json('data.result');
    $store = app(PolicySnapshot::class);
    $store->remember('school', $school, $data['version'], $data['values'], [], keys: [$alias], strictKeys: $data['strict_keys']);
    expect($store->markStale([$floorKey], $data['version'] + 1))->toBe(1)
        ->and($store->fresh('school', $school, [$alias]))->toBeNull();

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($settings, $country): void {
        $settings->put(key: 'privacy.att_retention_floor_days', level: 'country', scopeId: $country, value: 900);
    });
    $changed = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot-v2', snapshotEnvelope($payload));
    expect($changed->status())->toBe(200)
        ->and($changed->json('data.result.values'))->toBe([$alias => 900, $key => 900, $floorKey => 900])
        ->and($changed->json('data.result.version'))->toBeGreaterThan($v2->json('data.result.version'));
});

it('keeps retention alias strictness and canonical invalidation in the local snapshot', function (): void {
    $key = 'privacy.ai_task_retention_days';
    $alias = 'retention.'.$key.'.days';
    SetDefinition::query()->where('key', $key)->update(['freshness' => 'strict']);
    $school = (string) Str::uuid();
    $response = $this->withToken(SNAPSHOT_BEARER)->postJson('/internal/v1/settings/snapshot-v2', snapshotEnvelope([
        'keys' => [$alias], 'scope_type' => 'school', 'scope_id' => $school,
    ]));
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result.strict_keys'))->toBe([$key, $alias]);
    $data = $response->json('data.result');
    $store = app(PolicySnapshot::class);
    $store->remember('school', $school, $data['version'], $data['values'], [], keys: [$alias], strictKeys: $data['strict_keys']);
    $row = $store->fresh('school', $school, [$alias, $key]);
    expect($row)->not->toBeNull()
        ->and($store->strictKeys($row))->toBe([$key, $alias])
        ->and($store->markStale([$key], $data['version'] + 1))->toBe(1)
        ->and($store->fresh('school', $school, [$alias]))->toBeNull();
    expect(fn () => $store->assertCurrent('school', $school, $data['version']))->toThrow(LogicException::class, 'устарел');
});

it('does not invent day aliases for years hours floors missing or inactive retention settings', function (): void {
    SetDefinition::query()->where('key', 'ai.derived_artifacts_retention_days')->update(['is_active' => false]);
    $missing = [
        'retention.privacy.crisis_event_retention_years.days',
        'retention.platform.outbox_delivered_retention_hours.days',
        'retention.privacy.att_retention_floor_days.days',
        'retention.platform.unknown_retention_days.days',
        'retention.ai.derived_artifacts_retention_days.days',
    ];
    $zero = 'retention.gov.ministry_staff_retention_days.days';
    $result = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): array => app(SettingsResolver::class)->snapshot([...$missing, $zero, 'privacy.crisis_event_retention_years']));
    expect($result['missing'])->toBe($missing)
        ->and(array_intersect_key($result['values'], array_flip($missing)))->toBe(array_fill_keys($missing, null))
        ->and($result['values'][$zero])->toBe(0)
        ->and($result['values']['gov.ministry_staff_retention_days'])->toBe(0)
        ->and($result['values']['privacy.crisis_event_retention_years'])->toBe(3);
});

it('preserves every catalogued day retention value through mixed alias keysets', function (): void {
    $keys = [];
    foreach (app(SettingsCatalog::class)->definitions() as $definition) {
        $key = $definition['key'];
        if (str_ends_with($key, '_retention_days') || str_ends_with($key, '.retention_days')) {
            $keys[] = $key;
        }
    }
    expect($keys)->toHaveCount(20);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($keys): void {
        $resolver = app(SettingsResolver::class);
        $canonical = $resolver->snapshot($keys);
        $aliases = array_map(fn (string $key): string => 'retention.'.$key.'.days', $keys);
        foreach ([$aliases, [...$keys, ...$aliases], [...$aliases, ...$keys]] as $requested) {
            $result = $resolver->snapshot($requested);
            expect($result['missing'])->toBe([])
                ->and($result['version'])->toBe($canonical['version']);
            foreach ($keys as $key) {
                expect($result['values']['retention.'.$key.'.days'])->toBe($canonical['values'][$key])
                    ->and($result['values'][$key])->toBe($canonical['values'][$key]);
            }
        }
    });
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
