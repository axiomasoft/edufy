<?php

declare(strict_types=1);

use Edufy\Kernel\KernelServiceProvider;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use Platform\Infrastructure\Erasure\RegistryBinding;
use Platform\Infrastructure\Lifecycle\RegistryImpl;
use Platform\Infrastructure\Settings\SettingsCatalog;

use function Platform\Tests\Support\catalogDefinitions;
use function Platform\Tests\Support\clearCatalogFiles;

require_once __DIR__.'/../../Support/CatalogFiles.php';

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
});

afterEach(fn () => clearCatalogFiles());

it('preserves the complete Platform lifecycle declarations in the release catalog', function (): void {
    $file = app(ContractCatalog::class)->contractsDir.'/platform/platform/v1/lifecycle.json';
    $catalog = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $snapshot = app(LocalLifecycleRegistry::class)->snapshot();
    $policies = [];
    foreach ($catalog['policies'] as $entry) {
        $policies[$entry['model']] = $entry['policy'];
    }
    $erasures = [];
    foreach ($catalog['erasure'] as $entry) {
        sort($entry['models']);
        $erasures[$entry['contour']] = array_diff_key($entry, ['contour' => true]);
    }
    $actual = array_map(fn (array $entry): array => array_diff_key($entry, ['policies_present_at_registration' => true]), $snapshot['erasures']);
    expect($catalog['service'])->toBe('platform')->and($snapshot['policies'])->toEqual($policies)->and($actual)->toEqual($erasures);
});

it('refuses a malformed lifecycle release before registering any policy or erasure declaration', function (): void {
    $file = app(ContractCatalog::class)->contractsDir.'/platform/platform/v1/lifecycle.json';
    $catalog = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    catalogDefinitions(catalogDefinitions());
    $directory = app('platform.tests.catalog_directory');
    $target = $directory.'/platform/platform/v1/lifecycle.json';
    $declarations = new LocalLifecycleRegistry(KernelServiceProvider::allowsClass());
    $registry = new RegistryImpl(container: app(), declarations: $declarations);
    $binding = new RegistryBinding(registry: $registry, contracts: new ContractCatalog($directory));
    $catalog['erasure'][0]['handler'] = 'Identity\\Infrastructure\\Erasure\\IdentityErasureHandler';
    file_put_contents($target, json_encode($catalog, JSON_THROW_ON_ERROR));
    expect(fn () => $binding->register())->toThrow(LogicException::class, 'Foreign lifecycle class');
    expect($declarations->snapshot())->toBe(['policies' => [], 'erasures' => []]);
    unlink($target);
    expect(fn () => $binding->register())->toThrow(LogicException::class, 'missing');
});

it('loads the complete release catalogs rather than legacy config and synchronizes twice without changes', function (): void {
    $expected = catalogDefinitions();
    config(['settings.definitions' => []]);
    expect(catalogDefinitions())->toBe($expected)->and($expected)->toHaveCount(128);
    $this->artisan('platform:catalog:sync')->assertSuccessful();
    $rows = SetDefinition::query()->orderBy('key')->get()->toArray();
    $this->artisan('platform:catalog:sync')->assertSuccessful();
    expect(SetDefinition::query()->orderBy('key')->get()->toArray())->toBe($rows);
});

it('marks a removed definition inactive and preserves its stored override', function (): void {
    $entries = catalogDefinitions();
    catalogDefinitions($entries);
    $this->artisan('platform:catalog:sync')->assertSuccessful();
    $key = 'platform.outbox_relay_batch_size';
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SettingsPort::class)
        ->put(key: $key, level: 'platform', scopeId: null, value: 100));
    catalogDefinitions(array_values(array_filter($entries, fn (array $entry): bool => $entry['key'] !== $key)));
    $this->artisan('platform:catalog:sync')->assertSuccessful();
    expect(SetDefinition::query()->where('key', $key)->value('is_active'))->toBeFalse()
        ->and(json_decode(DB::table('set_values')->where('definition_key', $key)->value('value'), true))->toBe(100);
});

it('validates every definition before applying any part of a release', function (): void {
    $entries = catalogDefinitions();
    catalogDefinitions($entries);
    $this->artisan('platform:catalog:sync')->assertSuccessful();
    $before = SetDefinition::query()->orderBy('key')->get()->toArray();
    $entries[0]['default_value'] = 'invalid-setting-value';
    catalogDefinitions($entries);
    expect(fn () => app(SettingsCatalog::class)->synchronize())->toThrow(ValidationException::class);
    expect(SetDefinition::query()->orderBy('key')->get()->toArray())->toBe($before);
});

it('refuses a missing, foreign-service or duplicate catalog before mutating the projection', function (): void {
    $entries = catalogDefinitions();
    catalogDefinitions($entries);
    $this->artisan('platform:catalog:sync')->assertSuccessful();
    $before = SetDefinition::query()->orderBy('key')->get()->toArray();
    $file = app('platform.tests.catalog_directory').'/platform/platform/v1/settings.json';
    foreach ([['service' => 'identity', 'definitions' => $entries],
        ['service' => 'platform', 'definitions' => [...$entries, $entries[0]]]] as $document) {
        file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR));
        expect(fn () => app(SettingsCatalog::class)->synchronize())->toThrow(LogicException::class);
    }
    unlink($file);
    expect(fn () => app(SettingsCatalog::class)->synchronize())->toThrow(LogicException::class, 'missing');
    expect(SetDefinition::query()->orderBy('key')->get()->toArray())->toBe($before);
});
