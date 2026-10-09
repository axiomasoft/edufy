<?php

use Illuminate\Support\Facades\File;
use Platform\Application\Registry\ModuleRegistryReader;
use Platform\Application\Registry\ModuleTreeConsistency;
use Tests\Support\ModuleTestSelection;

/**
 * Deptrac edges allowed beyond map depends_on (shared ports / tenancy), keyed by consumer module.
 *
 * @var array<string, list<string>>
 */
const DEPTRAC_SHARED_LAYER_EDGES = [
    'Moderation' => ['BillingContracts'],
];

function moduleRegistry(): ModuleRegistryReader
{
    return ModuleRegistryReader::fromProjectMap();
}

it('keeps the module registry, PSR-4 entries, directories and Deptrac module layers aligned', function (): void {
    $registry = moduleRegistry()->modules();
    $composer = json_decode(File::get(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
    $psr4 = $composer['autoload']['psr-4'];
    $deptrac = File::get(base_path('deptrac.yaml'));

    expect($registry)->toHaveCount(21);

    foreach ($registry as $module) {
        // A2.2: modules are path packages in modules/<service>/<Module>; their PSR-4 lives in the
        // module composer.json. Registry `path` stays legacy until A2.3 updates modules.json.
        expect($psr4)->not->toHaveKey($module['namespace']);
        $packageComposer = \Edufy\Kernel\Support\ModulePath::resolve(base_path(), "{$module['name']}/composer.json");
        $package = json_decode(File::get($packageComposer), true, flags: JSON_THROW_ON_ERROR);
        expect($package['autoload']['psr-4'][$module['namespace']] ?? null)->toBe('src/');
        expect(File::isDirectory(dirname($packageComposer).'/src'))->toBeTrue();
        expect($deptrac)->toContain("name: {$module['name']}");
        expect($deptrac)->toContain("name: {$module['name']}Contracts");
    }
});

it('keeps the module dependency map topological', function (): void {
    $modules = moduleRegistry()->modules();
    $positions = array_flip(array_column($modules, 'name'));

    foreach ($modules as $module) {
        foreach ($module['depends_on'] as $dependency) {
            expect($positions[$dependency])->toBeLessThan($positions[$module['name']]);
        }
    }
});

it('keeps every registered test attributable to one module owner or one global gate', function (): void {
    $selector = ModuleTestSelection::fromProject(base_path());

    expect($selector->ownershipIssues())->toBeEmpty();
});

it('keeps one registry-bound context passport for every module', function (): void {
    $modules = moduleRegistry()->modules();
    $requiredSections = [
        '## Назначение',
        '## Термины',
        '## Данные',
        '## Публичные порты',
        '## Зависимости',
        '## Инварианты',
        '## Точки входа',
        '## Тесты',
    ];

    foreach ($modules as $module) {
        $path = \Edufy\Kernel\Support\ModulePath::resolve(base_path(), "{$module['name']}/CONTEXT.md");
        expect(File::isFile($path))->toBeTrue("Missing module passport: {$path}");
        $contents = File::get($path);
        $dependencies = $module['depends_on'] === []
            ? '—'
            : implode(', ', array_map(static fn (string $dependency): string => "`{$dependency}`", $module['depends_on']));

        $physicalPath = substr(dirname($path), strlen(base_path()) + 1).'/src/';

        expect($contents)
            ->toContain("**Registry:** `{$module['name']}` · `{$module['module_short']}` · `{$module['namespace']}` · `{$physicalPath}`")
            ->toContain("**Registry dependencies:** {$dependencies}");

        foreach ($requiredSections as $section) {
            expect($contents)->toContain($section);
        }
    }
});

it('keeps deptrac module edges aligned with the registry depends_on plus documented shared layers', function (): void {
    $registry = moduleRegistry()->modulesByName();
    $deptrac = File::get(base_path('deptrac.yaml'));

    foreach ($registry as $moduleName => $module) {
        expect(preg_match('/^    '.$moduleName.': \[([^\]]+)\]$/m', $deptrac, $matches))->toBe(1);

        $layers = array_map('trim', explode(',', $matches[1]));
        $sharedModules = array_map(
            static fn (string $contractsLayer): string => substr($contractsLayer, 0, -strlen('Contracts')),
            DEPTRAC_SHARED_LAYER_EDGES[$moduleName] ?? []
        );
        $allowedModules = array_merge($module['depends_on'], $sharedModules);

        foreach ($layers as $layer) {
            if (! str_ends_with($layer, 'Contracts') || $layer === "{$moduleName}Contracts") {
                continue;
            }

            $dependency = substr($layer, 0, -strlen('Contracts'));
            expect($allowedModules)->toContain($dependency);
        }

        foreach (DEPTRAC_SHARED_LAYER_EDGES[$moduleName] ?? [] as $sharedLayer) {
            expect($layers)->toContain($sharedLayer);
        }
    }
});

it('keeps the Billing to SchoolOrg compatibility edge narrowed to the exact School model', function (): void {
    $deptrac = File::get(base_path('deptrac.yaml'));
    expect(preg_match('/^    Billing: \[([^\]]+)\]$/m', $deptrac, $matches))->toBe(1);
    $billingLayers = array_map('trim', explode(',', $matches[1]));

    expect($deptrac)
        ->toContain("name: SchoolOrgSchoolModel, collectors: [{ type: classLike, value: '^SchoolOrg\\\\Domain\\\\Models\\\\School$' }]")
        ->and($deptrac)->toContain("must_not: [{ type: classLike, value: '^SchoolOrg\\\\Domain\\\\Models\\\\School$' }]")
        ->and($billingLayers)->toContain('SchoolOrgSchoolModel')
        ->and($billingLayers)->not->toContain('SchoolOrg');
});

it('does not leave composer PSR-4 module roots outside the registry', function (): void {
    $registryNamespaces = array_column(moduleRegistry()->modules(), 'namespace');
    $composer = json_decode(File::get(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
    $psr4 = $composer['autoload']['psr-4'];
    $packages = File::glob(base_path('modules/*/*/composer.json'));
    expect($packages)->not->toBeEmpty();

    foreach ($packages as $packageComposer) {
        $package = json_decode(File::get($packageComposer), true, flags: JSON_THROW_ON_ERROR);
        $packageRoot = substr(dirname($packageComposer), strlen(base_path()) + 1);

        foreach ($package['autoload']['psr-4'] ?? [] as $namespace => $path) {
            $psr4[$namespace] = $packageRoot.'/'.$path;
        }
    }

    $extras = ModuleTreeConsistency::unregisteredModulePsr4(
        psr4: $psr4,
        registryNamespaces: $registryNamespaces,
    );

    expect($extras)->toBeEmpty();
});

it('does not leave Modules directories outside the registry', function (): void {
    // A2.2: the legacy Modules/ root must stay absent; every modules/<service>/ directory is checked.
    expect(File::isDirectory(base_path('Modules')))->toBeFalse();
    $serviceRoots = File::directories(base_path('modules'));
    expect($serviceRoots)->not->toBeEmpty();
    $extras = [];

    foreach ($serviceRoots as $serviceRoot) {
        $extras = [...$extras, ...ModuleTreeConsistency::unregisteredDirectories(
            modulesRoot: $serviceRoot,
            registryNames: moduleRegistry()->moduleNames(),
        )];
    }

    expect($extras)->toBeEmpty();
});

it('does not leave extra Deptrac product layers outside the registry', function (): void {
    $extras = ModuleTreeConsistency::unregisteredDeptracProductLayers(
        deptracYaml: File::get(base_path('deptrac.yaml')),
        registryNames: moduleRegistry()->moduleNames(),
    );

    expect($extras)->toBeEmpty();
});

it('keeps scaffold provider headers aligned with ADR-004 and rejects the old Action-suffix hint', function (): void {
    $stub = File::get(base_path('modules/platform/Platform/stubs/module/module-provider.stub'));

    expect($stub)->toContain('Contracts is the only public module surface')
        ->and($stub)->toContain('Neighbor modules depend on Contracts')
        ->and($stub)->toContain('without an Action suffix')
        ->and($stub)->not->toContain('Use the Action and Service suffixes')
        ->and($stub)->not->toContain('Actions are external entry points');

    $mismatched = [];

    foreach (File::glob(base_path('modules/*/*/src/*ServiceProvider.php')) as $path) {
        $contents = File::get($path);

        if (! str_contains($contents, 'Contracts is the only public module surface')) {
            continue;
        }

        if (
            ! str_contains($contents, 'Neighbor modules depend on Contracts')
            || str_contains($contents, 'Use the Action and Service suffixes')
            || str_contains($contents, 'Actions are external entry points')
        ) {
            $mismatched[] = $path;
        }
    }

    expect($mismatched)->toBeEmpty();
});
