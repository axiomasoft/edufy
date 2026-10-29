<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;

// T3 (settings-invariants S3): version = max(change_seq) of the keys; monotonic, forget raises it, other keys do not.
use function Platform\Tests\Support\catalogDefinitions;
use function Platform\Tests\Support\clearCatalogFiles;

require_once __DIR__.'/../../Support/CatalogFiles.php';

afterEach(function (): void {
    clearCatalogFiles();
    // Seeds commit outside the RefreshDatabase wrapper and would leak into the next case.
    RefreshDatabaseState::$migrated = false;
});

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    // ServiceTestCase runs the canonical-reference SQL hook after RefreshDatabase starts its read-committed
    // wrapper. snapshot() throws LogicException inside that wrapper, so leave it. Catalog seeds then commit
    // in read committed; snapshot() opens its own REPEATABLE READ.
    DB::rollBack(0);
    CanonicalReferenceDouble::accept();
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
});

function snapshotVersion(): int
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => app(SettingsPort::class)->snapshot(['privacy.att_retention_days'])['version']);
}

it('raises the version on put and forget of the key, not on another key or an unchanged catalog sync', function (): void {
    $settings = app(SettingsPort::class);
    $start = snapshotVersion();
    expect($start)->toBeGreaterThan(0);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($settings, $start): void {
        $settings->put(key: 'privacy.att_retention_days', level: 'platform', scopeId: null, value: 1000);
        $afterPut = snapshotVersion();
        expect($afterPut)->toBeGreaterThan($start);

        $settings->put(key: 'msg.parent_teacher_hours', level: 'platform', scopeId: null, value: ['from' => '08:00', 'to' => '20:00']);
        expect(snapshotVersion())->toBe($afterPut);

        $settings->forget(key: 'privacy.att_retention_days', level: 'platform', scopeId: null);
        $afterForget = snapshotVersion();
        expect($afterForget)->toBeGreaterThan($afterPut);

        $this->seed(SetDefinitionsSeeder::class);
        expect(snapshotVersion())->toBe($afterForget);
    });
});

it('does not raise the version when the writing transaction rolls back', function (): void {
    $settings = app(SettingsPort::class);
    $start = snapshotVersion();
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($settings): void {
        try {
            DB::transaction(function () use ($settings): void {
                $settings->put(key: 'privacy.att_retention_days', level: 'platform', scopeId: null, value: 1000);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
    });
    expect(snapshotVersion())->toBe($start)
        ->and(app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => DomainEventOutbox::query()
            ->where('name', 'platform.settings.snapshot_changed')->count()))->toBe(0);
});

it('does not raise a school version for a write in a foreign school scope, and the own write emits snapshot_changed', function (): void {
    $entry = ['key' => 'platform.test_school_version', 'category' => 'platform', 'value_type' => 'int',
        'default_value' => 200, 'scope_levels' => ['school'], 'constraints' => ['min' => 1, 'max' => 1000],
        'value_schema' => ['type' => 'integer'], 'schema_version' => 1, 'resolution' => 'replace', 'minimum_key' => null];
    catalogDefinitions([...catalogDefinitions(), $entry]);
    $this->seed(SetDefinitionsSeeder::class);
    SetScopeLevel::query()->where('key', 'school')->update(['is_active' => true]);
    [$own, $foreign] = [(string) Str::uuid(), (string) Str::uuid()];
    $settings = app(SettingsPort::class);
    $settings->registerParents('school', fn (string $id): array => []);
    $tenant = app(TenantContext::class);
    $version = fn (): int => $tenant->runFor(new TenantKey('school', $own), fn (): int => $settings->snapshot(['platform.test_school_version'])['version']);
    $start = $version();

    $tenant->runFor(new TenantKey('school', $foreign), fn () => $settings->put(key: 'platform.test_school_version', level: 'school', scopeId: $foreign, value: 300));
    expect($version())->toBe($start);

    $tenant->runFor(new TenantKey('school', $own), fn () => $settings->put(key: 'platform.test_school_version', level: 'school', scopeId: $own, value: 400));
    expect($version())->toBeGreaterThan($start);

    $events = $tenant->runFor(TenantKey::platform(), fn () => DomainEventOutbox::query()->where('name', 'platform.settings.snapshot_changed')->orderBy('created_at')->get());
    $last = $events->last()->payload;
    $last = is_array($last) ? $last : json_decode((string) $last, true);
    expect($events->last()->school_id)->toBeNull()
        ->and($last)->toMatchArray(['scope_level' => 'school', 'scope_id' => $own, 'changed_keys' => ['platform.test_school_version']])
        ->and($last['revision'])->toBe($version());
});

it('S5: the snapshot answer names the requested keys the catalog declares freshness=strict', function (): void {
    $snapshot = fn (): array => app(TenantContext::class)->runFor(TenantKey::platform(), fn (): array => app(SettingsPort::class)->snapshot(['privacy.att_retention_days']));
    expect($snapshot()['strict_keys'])->toBe([]);

    SetDefinition::query()->where('key', 'privacy.att_retention_days')->update(['freshness' => 'strict']);
    expect($snapshot()['strict_keys'])->toBe(['privacy.att_retention_days']);
});

it('covers every requested key and hashes the unique sorted keyset, including missing definitions', function (): void {
    $known = 'privacy.att_retention_days';
    $missing = 'platform.unknown_snapshot_key';
    $snapshot = fn (array $keys): array => app(TenantContext::class)->runFor(TenantKey::platform(),
        fn (): array => app(SettingsPort::class)->snapshot($keys));
    $result = $snapshot([$missing, $known, $missing]);
    $keys = [$missing, $known];
    sort($keys, SORT_STRING);

    expect(array_keys($result['values']))->toBe([$missing, $known])
        ->and($result['values'][$known])->toBe(730)
        ->and($result['values'][$missing])->toBeNull()
        ->and($result['missing'])->toBe([$missing])
        ->and($result['keyset_hash'])->toBe(hash('sha256', json_encode($keys, JSON_THROW_ON_ERROR)))
        ->and($snapshot([$known, $missing])['keyset_hash'])->toBe($result['keyset_hash']);
});

it('reports inactive definitions as missing without weakening strict active keys', function (): void {
    SetDefinition::query()->where('key', 'privacy.att_retention_days')->update(['freshness' => 'strict']);
    SetDefinition::query()->where('key', 'msg.parent_teacher_hours')->update(['is_active' => false, 'freshness' => 'strict']);
    $result = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): array => app(SettingsPort::class)
        ->snapshot(['privacy.att_retention_days', 'msg.parent_teacher_hours']));

    expect($result['strict_keys'])->toBe(['privacy.att_retention_days'])
        ->and($result['missing'])->toBe(['msg.parent_teacher_hours'])
        ->and($result['values']['msg.parent_teacher_hours'])->toBeNull();
});
