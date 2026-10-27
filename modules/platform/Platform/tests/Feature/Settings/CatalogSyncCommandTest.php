<?php

declare(strict_types=1);

use Edufy\Kernel\KernelServiceProvider;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use Platform\Infrastructure\Erasure\RegistryBinding;
use Platform\Infrastructure\Lifecycle\LifecycleCatalog;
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
    $this->artisan('platform:catalog:sync')->expectsOutput('lifecycle catalogs validated: 12 services')->assertSuccessful();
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

it('reads every lifecycle release as descriptors without loading foreign classes', function (): void {
    $reader = app(LifecycleCatalog::class);
    $loaded = [];
    $observe = static function (string $class) use (&$loaded): void {
        $loaded[] = $class;
    };
    spl_autoload_register($observe, prepend: true);
    try {
        $catalogs = $reader->declarations();
    } finally {
        spl_autoload_unregister($observe);
    }
    expect($loaded)->toBe([])->and($catalogs)->toHaveCount(12)
        ->and(array_sum(array_map(fn (array $catalog): int => count($catalog['policies']), $catalogs)))->toBe(31)
        ->and(array_sum(array_map(fn (array $catalog): int => count($catalog['erasure']), $catalogs)))->toBe(33);
    foreach ($catalogs as $service => $catalog) {
        $expected = json_decode(file_get_contents(app(ContractCatalog::class)->contractsDir.'/'.$service.'/platform/v1/lifecycle.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($catalog)->toBe($expected);
    }
});

it('rejects an incomplete lifecycle release before changing any setting', function (string $mutation): void {
    $entries = catalogDefinitions();
    catalogDefinitions($entries);
    $this->artisan('platform:catalog:sync')->assertSuccessful();
    $before = SetDefinition::query()->orderBy('key')->get()->toArray();
    foreach ($entries as &$entry) {
        if ($entry['key'] === 'platform.outbox_relay_batch_size') {
            $entry['default_value']++;
        }
    }
    unset($entry);
    catalogDefinitions($entries);
    $file = app('platform.tests.catalog_directory').'/ai/platform/v1/lifecycle.json';
    $catalog = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    switch ($mutation) {
        case 'owner':
            $catalog['service'] = 'platform';
            break;
        case 'duplicate policy':
            $catalog['policies'][] = $catalog['policies'][0];
            break;
        case 'duplicate erasure model':
            $catalog['erasure'][1]['models'][] = $catalog['erasure'][0]['models'][0];
            break;
        case 'incomplete erasure':
            unset($catalog['erasure'][0]['retention_basis']);
            break;
        case 'missing':
            unlink($file);
            break;
    }
    if ($mutation !== 'missing') {
        file_put_contents($file, json_encode($catalog, JSON_THROW_ON_ERROR));
    }
    // The fixture combines the settings under platform, so also retain an ai settings owner for this check.
    file_put_contents(dirname($file).'/settings.json', '{"service":"ai","definitions":[]}');
    expect(fn () => $this->artisan('platform:catalog:sync')->run())->toThrow(LogicException::class);
    expect(SetDefinition::query()->orderBy('key')->get()->toArray())->toBe($before);
})->with(['owner', 'duplicate policy', 'duplicate erasure model', 'incomplete erasure', 'missing']);

it('boots the remaining wire boundary and preserves school directory authentication and refusal', function (): void {
    $token = 'platform-catalog-boundary-bearer-0000000001';
    $operation = 'platform.lifecycle_school_directory.school_ids';
    config(['platform.wire.credentials' => [['caller' => 'school', 'sha256' => hash('sha256', $token),
        'testing' => true, 'operations' => [$operation]]]]);
    $schools = Mockery::mock(LifecycleSchoolDirectory::class);
    $schools->shouldReceive('schoolIds')->once()->andReturn(['01920000-0000-7000-8000-000000000001']);
    $schools->shouldReceive('schoolIds')->once()->andThrow(new CapabilityUnavailable($operation, 'platform', 'no current acknowledgement'));
    app()->instance(LifecycleSchoolDirectory::class, $schools);
    $wire = app(WireKernel::class);
    $operations = json_decode(file_get_contents(app(ContractCatalog::class)->contractsDir.'/platform/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
    $source = array_values(array_filter($operations['operations'], fn (array $entry): bool => $entry['id'] === $operation))[0];
    $request = $source['examples']['request'];
    $request['payload'] = (object) $request['payload'];
    $body = json_encode($request, JSON_THROW_ON_ERROR);
    expect($wire->handle('POST', $source['path'], [], $body)->status)->toBe(401);
    $headers = ['authorization' => 'Bearer '.$token];
    $response = $wire->handle('POST', $source['path'], $headers, $body);
    expect($response->status)->toBe(200)->and($response->body['data']->result)->toBe(['01920000-0000-7000-8000-000000000001']);
    $response = $wire->handle('POST', $source['path'], $headers, $body);
    expect($response->status)->toBe(503)->and($response->body['code'])->toBe('unavailable');
    foreach (['data-lifecycle-registry/register', 'data-lifecycle-registry/register-erasure',
        'data-lifecycle-registry/policies', 'data-lifecycle-registry/erasure-handlers',
        'settings-catalog-sync/synchronize', 'retention-days/days'] as $retired) {
        expect($wire->handle('POST', '/internal/v1/'.$retired, $headers, '{}')->status)->toBe(404);
    }
});
