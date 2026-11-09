<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;

use function Platform\Tests\Support\catalogDefinitions;
use function Platform\Tests\Support\clearCatalogFiles;

require_once __DIR__.'/../Support/CatalogFiles.php';

afterEach(fn () => clearCatalogFiles());

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    $entry = ['key' => 'platform.test_territorial', 'category' => 'platform', 'value_type' => 'int',
        'default_value' => 200, 'scope_levels' => ['school', 'region', 'country'], 'constraints' => ['min' => 1, 'max' => 1000],
        'value_schema' => ['type' => 'integer'], 'schema_version' => 1, 'resolution' => 'replace', 'minimum_key' => null];
    catalogDefinitions([...catalogDefinitions(), $entry]);
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    SetScopeLevel::query()->where('key', 'school')->update(['is_active' => true]);
    $this->country = (object) ['id' => (string) Str::uuid()];
    $this->region = (object) ['id' => (string) Str::uuid()];
    $this->school = (object) ['id' => (string) Str::uuid()];
    $this->other = (object) ['id' => (string) Str::uuid()];
    $this->settings = app(SettingsPort::class);
    $this->tenant = app(TenantContext::class);
    $this->settings->registerScope('country', fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || $id === $this->country->id);
    $this->settings->registerScope('region', fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || $id === $this->region->id);
    $this->settings->registerParents('school', fn (string $id): array => $id === $this->school->id
        ? ['country' => $this->country->id, 'region' => $this->region->id]
        : ($id === $this->other->id ? [] : throw new LogicException('School has no verified territorial parent.')));
});

it('uses the approved ordinary attachment default and minimum with a stronger territorial floor', function (): void {
    $key = 'privacy.att_retention_days';
    $this->tenant->runFor(TenantKey::platform(), function () use ($key): void {
        expect($this->settings->resolve(key: $key))->toBe(730);
        foreach ([0, -1, 180, 364, '730'] as $value) {
            expect(fn () => $this->settings->put(key: $key, level: 'country', scopeId: $this->country->id, value: $value))->toThrow(ValidationException::class);
        }
        $this->settings->put(key: $key, level: 'country', scopeId: $this->country->id, value: 365);
    });
    $this->tenant->runFor(new TenantKey('school', $this->school->id), fn () => expect($this->settings->resolve(key: $key))->toBe(365));
    $this->tenant->runFor(TenantKey::platform(), fn () => $this->settings->put(key: 'privacy.att_retention_floor_days', level: 'country', scopeId: $this->country->id, value: 800));
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($key): void {
        $value = $this->settings->explain(key: $key, authoritative: true);
        expect($value['value'])->toBe(800)->and($value['raw_value'])->toBe(365);
        expect($this->settings->resolveMany(keys: [$key])[$key])->toBe(800);
    });
    $this->tenant->runFor(TenantKey::platform(), function () use ($key): void {
        expect(fn () => $this->settings->put(key: $key, level: 'country', scopeId: $this->country->id, value: 730))->toThrow(ValidationException::class);
        $this->settings->forget(key: $key, level: 'country', scopeId: $this->country->id);
    });
    $this->tenant->runFor(new TenantKey('school', $this->school->id), fn () => expect($this->settings->resolve(key: $key))->toBe(800));
});

it('enforces school territory consistency in the database and leaves legacy schools unassigned', function (): void {
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->other->id), fn () => $this->settings->resolve(key: 'platform.test_territorial', scopeIds: ['country' => $this->country->id])))
        ->toThrow(LogicException::class);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school->id), fn () => $this->settings->resolve(key: 'platform.test_territorial', scopeIds: ['country' => (string) Str::uuid()])))
        ->toThrow(LogicException::class);
});

it('resolves multiple keys with one values query and matches scalar inheritance', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        $keys = ['platform.test_territorial', 'ntf.retention_days', 'audit.retention_days'];
        $this->settings->put(key: 'platform.test_territorial', level: 'school', scopeId: $this->school->id, value: 300);
        $expected = [];
        foreach ($keys as $key) {
            $expected[$key] = $this->settings->resolve(key: $key);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $actual = $this->settings->resolveMany(keys: $keys);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        expect($actual)->toBe($expected)->and(collect($queries)->filter(fn (array $query): bool => str_contains($query['query'], 'from "set_values"'))->count())->toBe(1);
    });
});

it('validates personal and class carriers even for keys that do not use those overrides', function (): void {
    $user = (string) Str::uuid();
    $unrelated = (string) Str::uuid();
    $class = (string) Str::uuid();
    SetScopeLevel::query()->where('key', 'user')->update(['is_active' => true]);
    $this->tenant->runFor(new TenantKey('person', $user), function () use ($user): void {
        expect($this->settings->resolve(key: 'ntf.digest_mode', scopeIds: ['user' => $user]))->toBe('realtime');
        $this->settings->put(key: 'ntf.digest_mode', level: 'user', scopeId: $user, value: 'daily_digest');
        expect($this->settings->resolve(key: 'ntf.digest_mode', scopeIds: ['user' => $user]))->toBe('daily_digest');
    });
    $this->tenant->runFor(new TenantKey('person', $user), function () use ($unrelated, $class): void {
        expect(fn () => $this->settings->resolve(key: 'ntf.retention_days', scopeIds: ['user' => $unrelated]))->toThrow(LogicException::class);
        expect(fn () => $this->settings->resolve(key: 'ntf.retention_days', scopeIds: ['class' => $class]))->toThrow(LogicException::class);
    });
});

it('preserves explicitly declared catalog schemas and nullable scalar formats', function (): void {
    expect(SetDefinition::query()->where('key', 'privacy.att_retention_floor_days')->firstOrFail()->value_schema['minimum'])->toBe(0);
    $definition = SetDefinition::factory()->create(['value_type' => 'int', 'default_value' => null, 'scope_levels' => [],
        'value_schema' => ['type' => ['integer', 'null']]]);
    $this->tenant->runFor(TenantKey::platform(), function () use ($definition): void {
        $this->settings->put(key: $definition->key, level: 'platform', scopeId: null, value: null);
        expect($this->settings->explain(key: $definition->key)['source']['level'])->toBe('platform');
    });
});

it('inherits verified country and region and forget restores its parent', function (): void {
    $key = 'platform.test_territorial';
    $this->tenant->runFor(TenantKey::platform(), function () use ($key): void {
        $this->settings->put(key: $key, level: 'platform', scopeId: null, value: 300);
        $this->settings->put(key: $key, level: 'country', scopeId: $this->country->id, value: 400);
        $this->settings->put(key: $key, level: 'region', scopeId: $this->region->id, value: 500);
    });
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($key): void {
        expect($this->settings->resolve(key: $key))->toBe(500);
        $this->settings->put(key: $key, level: 'school', scopeId: $this->school->id, value: 600, expectedRevision: 0);
        $explanation = $this->settings->explain(key: $key, authoritative: true);
        expect($explanation['value'])->toBe(600)->and($explanation['scope_ids']['country'])->toBe($this->country->id);
        $this->settings->forget(key: $key, level: 'school', scopeId: $this->school->id, expectedRevision: $explanation['source']['revision']);
        expect($this->settings->resolve(key: $key))->toBe(500)
            ->and(AuditLog::query()->where('action', 'settings.forgotten')->count())->toBe(1);
    });
    $this->tenant->runFor(new TenantKey('school', $this->other->id), fn () => expect($this->settings->resolve(key: $key))->toBe(300));
});

it('rejects forged ancestry, cross school writes and territory edits from school context', function (): void {
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        expect(fn () => $this->settings->resolve(key: 'platform.test_territorial', scopeIds: ['country' => (string) Str::uuid7()]))->toThrow(LogicException::class);
        expect(fn () => $this->settings->put(key: 'platform.test_territorial', level: 'school', scopeId: $this->other->id, value: 10))->toThrow(LogicException::class);
        expect(fn () => $this->settings->put(key: 'platform.test_territorial', level: 'country', scopeId: $this->country->id, value: 10))->toThrow(LogicException::class);
    });
    $this->tenant->runFor(new TenantKey('school', $this->other->id), fn () => expect(fn () => $this->settings->resolve(key: 'platform.test_territorial', scopeIds: ['country' => $this->country->id]))->toThrow(LogicException::class));
});

it('uses catalog defaults and detects a stale projection without losing an override', function (): void {
    SetDefinition::query()->where('key', 'platform.test_territorial')->update(['default_value' => 999]);
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        expect($this->settings->resolve(key: 'platform.test_territorial'))->toBe(200);
        $this->settings->put(key: 'platform.test_territorial', level: 'platform', scopeId: null, value: 400);
        $entries = catalogDefinitions();
        $entries[array_key_last($entries)]['default_value'] = 250;
        catalogDefinitions($entries);
        expect(fn () => $this->settings->resolve(key: 'platform.test_territorial'))->toThrow(LogicException::class);
        $this->seed(SetDefinitionsSeeder::class);
        expect($this->settings->resolve(key: 'platform.test_territorial'))->toBe(400);
    });
});

it('distinguishes false, zero, list, object and nullable override from absence', function (): void {
    foreach ([false, 0, [], new stdClass, (object) ['0' => 'x', '1' => (object) ['0' => 'nested']], null] as $index => $value) {
        $definition = SetDefinition::factory()->create(['key' => 'platform.test_shape_'.$index, 'value_type' => 'json',
            'default_value' => 'fallback', 'scope_levels' => [], 'value_schema' => ['type' => ['boolean', 'integer', 'array', 'object', 'null', 'string']]]);
        $this->tenant->runFor(TenantKey::platform(), function () use ($definition, $value): void {
            $this->settings->put(key: $definition->key, level: 'platform', scopeId: null, value: $value);
            $resolved = $this->settings->resolve(key: $definition->key);
            expect(json_encode($resolved))->toBe(json_encode($value));
            $this->settings->forget(key: $definition->key, level: 'platform', scopeId: null);
            expect($this->settings->resolve(key: $definition->key))->toBe('fallback');
        });
    }
});

it('validates the whole catalog before sync and deactivates removed keys without deleting values', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $key = 'platform.test_territorial';
        $this->settings->put(key: $key, level: 'platform', scopeId: null, value: 300);
        $id = SetDefinition::query()->where('key', $key)->value('id');
        $entries = catalogDefinitions();
        $entries[array_key_last($entries)]['default_value'] = 'invalid';
        catalogDefinitions($entries);
        expect(fn () => $this->seed(SetDefinitionsSeeder::class))->toThrow(ValidationException::class);
        expect(SetDefinition::query()->where('key', $key)->value('id'))->toBe($id);
        array_pop($entries);
        catalogDefinitions($entries);
        $this->seed(SetDefinitionsSeeder::class);
        expect(SetDefinition::query()->where('key', $key)->value('is_active'))->toBeFalse();
        expect(fn () => $this->settings->resolve(key: $key))->toThrow(ModelNotFoundException::class);
    });
});

it('refuses to publish incompatible schemas over preserved live overrides', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $key = 'platform.test_territorial';
        $this->settings->put(key: $key, level: 'platform', scopeId: null, value: 500);
        $hash = SetDefinition::query()->where('key', $key)->value('catalog_hash');
        $entries = catalogDefinitions();
        $entries[array_key_last($entries)]['constraints']['max'] = 400;
        catalogDefinitions($entries);
        expect(fn () => $this->seed(SetDefinitionsSeeder::class))->toThrow(ValidationException::class);
        expect(SetDefinition::query()->where('key', $key)->value('catalog_hash'))->toBe($hash);
        $entries[array_key_last($entries)]['constraints']['max'] = 1000;
        $entries[array_key_last($entries)]['schema_version'] = 2;
        catalogDefinitions($entries);
        expect(fn () => $this->seed(SetDefinitionsSeeder::class))->toThrow(LogicException::class);
        expect(SetDefinition::query()->where('key', $key)->value('catalog_hash'))->toBe($hash);
    });
});

it('validates nested schemas, exact decimal bounds and strict scalar types', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        expect(fn () => $this->settings->put(key: 'msg.parent_teacher_hours', level: 'platform', scopeId: null, value: ['from' => '25:00', 'to' => '20:00']))->toThrow(ValidationException::class);
        expect(fn () => $this->settings->put(key: 'msg.parent_teacher_hours', level: 'platform', scopeId: null, value: ['from' => '08:00']))->toThrow(ValidationException::class);
        expect(fn () => $this->settings->put(key: 'platform.test_territorial', level: 'platform', scopeId: null, value: '200'))->toThrow(ValidationException::class);
        expect(fn () => $this->settings->put(key: 'jrn.exam_weight_in_year', level: 'platform', scopeId: null, value: '1.000000000000000000000001'))->toThrow(ValidationException::class);
        $this->settings->put(key: 'jrn.exam_weight_in_year', level: 'platform', scopeId: null, value: '0.999999999999999999999999');
        expect($this->settings->resolve(key: 'jrn.exam_weight_in_year'))->toBe('0.999999999999999999999999');
    });
});

it('allows tightening moderation thresholds and rejects weakening crisis flags or bounds', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $definition = SetDefinition::query()->where('key', 'mod.ai_prescreen_thresholds')->firstOrFail();
        $value = $definition->default_value;
        $value['toxicity']['warn'] = '0.29';
        $this->settings->put(key: $definition->key, level: 'platform', scopeId: null, value: $value);
        $value['toxicity']['warn'] = '0.31';
        expect(fn () => $this->settings->put(key: $definition->key, level: 'platform', scopeId: null, value: $value))->toThrow(ValidationException::class);
        $value['toxicity']['warn'] = '0.29';
        $value['self_harm']['crisis'] = false;
        expect(fn () => $this->settings->put(key: $definition->key, level: 'platform', scopeId: null, value: $value))->toThrow(ValidationException::class);
    });
});

it('checks school thresholds against the current platform preset after platform changes', function (): void {
    $value = SetDefinition::query()->where('key', 'mod.ai_prescreen_thresholds')->firstOrFail()->default_value;
    $value['toxicity']['warn'] = '0.20';
    $this->tenant->runFor(TenantKey::platform(), fn () => $this->settings->put(key: 'mod.ai_prescreen_thresholds', level: 'platform', scopeId: null, value: $value));
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function () use ($value): void {
        $value['toxicity']['warn'] = '0.25';
        expect(fn () => $this->settings->put(key: 'mod.ai_prescreen_thresholds', level: 'school', scopeId: $this->school->id, value: $value))->toThrow(ValidationException::class);
        $value['toxicity']['warn'] = '0.19';
        $this->settings->put(key: 'mod.ai_prescreen_thresholds', level: 'school', scopeId: $this->school->id, value: $value);
    });
    $value['toxicity']['warn'] = '0.10';
    $this->tenant->runFor(TenantKey::platform(), fn () => $this->settings->put(key: 'mod.ai_prescreen_thresholds', level: 'platform', scopeId: null, value: $value));
    $this->tenant->runFor(new TenantKey('school', $this->school->id), fn () => expect(fn () => $this->settings->explain(key: 'mod.ai_prescreen_thresholds', authoritative: true))->toThrow(ValidationException::class));
});

it('aggregates all territorial floors and clamps old raw values while rejecting lower writes', function (): void {
    $entries = catalogDefinitions();
    $entries[array_key_last($entries)]['minimum_key'] = 'privacy.att_retention_floor_days';
    catalogDefinitions($entries);
    $this->seed(SetDefinitionsSeeder::class);
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $this->settings->put(key: 'privacy.att_retention_floor_days', level: 'platform', scopeId: null, value: 210);
        $this->settings->put(key: 'privacy.att_retention_floor_days', level: 'country', scopeId: $this->country->id, value: 250);
        $this->settings->put(key: 'privacy.att_retention_floor_days', level: 'region', scopeId: $this->region->id, value: 230);
    });
    $this->tenant->runFor(new TenantKey('school', $this->school->id), function (): void {
        $explanation = $this->settings->explain(key: 'platform.test_territorial', authoritative: true);
        expect($explanation['value'])->toBe(250)->and($explanation['raw_value'])->toBe(200)
            ->and($explanation['floor']['source']['level'])->toBe('country');
        expect(fn () => $this->settings->put(key: 'platform.test_territorial', level: 'school', scopeId: $this->school->id, value: 240))->toThrow(ValidationException::class);
    });
    $this->tenant->runFor(new TenantKey('school', $this->other->id), fn () => expect(fn () => $this->settings->resolve(key: 'platform.test_territorial'))->toThrow(LogicException::class));
});

it('rejects stale revisions including deletion and recreation and rolls audit back atomically', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $key = 'platform.test_territorial';
        $this->settings->put(key: $key, level: 'platform', scopeId: null, value: 300, expectedRevision: 0);
        $revision = $this->settings->explain(key: $key, authoritative: true)['source']['revision'];
        expect(fn () => $this->settings->put(key: $key, level: 'platform', scopeId: null, value: 400, expectedRevision: 0))->toThrow(ValidationException::class);
        $this->settings->forget(key: $key, level: 'platform', scopeId: null, expectedRevision: $revision);
        $this->settings->put(key: $key, level: 'platform', scopeId: null, value: 500, expectedRevision: 0);
        expect(fn () => $this->settings->put(key: $key, level: 'platform', scopeId: null, value: 600, expectedRevision: $revision))->toThrow(ValidationException::class);
        $count = AuditLog::query()->count();
        DB::beginTransaction();
        $this->settings->put(key: $key, level: 'platform', scopeId: null, value: 700);
        DB::rollBack();
        expect($this->settings->resolve(key: $key))->toBe(500)->and(AuditLog::query()->count())->toBe($count);
    });
});

it('rejects zero marketplace live recording retention days as perpetual storage (F-93)', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        expect(fn () => $this->settings->put(key: 'privacy.mkt_live_recording_retention_days', level: 'platform', scopeId: null, value: 0))->toThrow(ValidationException::class);
    });
});
