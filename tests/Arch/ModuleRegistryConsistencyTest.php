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
        expect($psr4[$module['namespace']] ?? null)->toBe($module['path']);
        expect(File::isDirectory(base_path($module['path'])))->toBeTrue();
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
        $path = base_path("Modules/{$module['name']}/CONTEXT.md");
        expect(File::isFile($path))->toBeTrue("Missing module passport: {$path}");
        $contents = File::get($path);
        $dependencies = $module['depends_on'] === []
            ? '—'
            : implode(', ', array_map(static fn (string $dependency): string => "`{$dependency}`", $module['depends_on']));

        expect($contents)
            ->toContain("**Registry:** `{$module['name']}` · `{$module['module_short']}` · `{$module['namespace']}` · `{$module['path']}`")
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
    $extras = ModuleTreeConsistency::unregisteredModulePsr4(
        psr4: $composer['autoload']['psr-4'],
        registryNamespaces: $registryNamespaces,
    );

    expect($extras)->toBeEmpty();
});

it('does not leave Modules directories outside the registry', function (): void {
    $extras = ModuleTreeConsistency::unregisteredDirectories(
        modulesRoot: base_path('Modules'),
        registryNames: moduleRegistry()->moduleNames(),
    );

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
    $stub = File::get(base_path('Modules/Platform/stubs/module/module-provider.stub'));

    expect($stub)->toContain('Contracts is the only public module surface')
        ->and($stub)->toContain('Neighbor modules depend on Contracts')
        ->and($stub)->toContain('without an Action suffix')
        ->and($stub)->not->toContain('Use the Action and Service suffixes')
        ->and($stub)->not->toContain('Actions are external entry points');

    $mismatched = [];

    foreach (File::glob(base_path('Modules/*/src/*ServiceProvider.php')) as $path) {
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
