<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Platform\Application\Registry\ModuleRegistryReader;
use Platform\Application\Registry\ModuleTreeConsistency;

it('detects an extra Modules directory that is absent from the registry fixture', function (): void {
    $root = storage_path('framework/testing/e14a-tree-'.bin2hex(random_bytes(4)));
    mkdir($root.'/GhostMod', recursive: true);
    mkdir($root.'/Platform', recursive: true);

    $extras = ModuleTreeConsistency::unregisteredDirectories(
        modulesRoot: $root,
        registryNames: ['Platform'],
    );

    expect($extras)->toBe(['GhostMod']);

    $files = new Filesystem;
    $files->deleteDirectory($root);
});

it('detects extra PSR-4 module roots outside a fixture registry', function (): void {
    $extras = ModuleTreeConsistency::unregisteredModulePsr4(
        psr4: [
            'Platform\\' => 'modules/platform/Platform/src/',
            'Platform\\Database\\Seeders\\' => 'modules/platform/Platform/database/seeders/',
            'GhostMod\\' => 'Modules/GhostMod/src/',
            'App\\' => 'app/',
        ],
        registryNamespaces: ['Platform\\'],
    );

    expect($extras)->toBe(['GhostMod\\']);
});

it('detects an extra Deptrac product layer that is not in the registry', function (): void {
    $yaml = <<<'YAML'
deptrac:
  layers:
    - { name: Platform, collectors: [] }
    - { name: PlatformContracts, collectors: [] }
    - { name: GhostMod, collectors: [] }
    - { name: SchoolTenancy, collectors: [] }
  ruleset:
    Platform: [PlatformContracts]
YAML;

    $extras = ModuleTreeConsistency::unregisteredDeptracProductLayers(
        deptracYaml: $yaml,
        registryNames: ['Platform'],
    );

    expect($extras)->toBe(['GhostMod']);
});

it('reports a cyclic depends_on in a fixture registry', function (): void {
    $markdown = <<<'MD'
```json
{
  "modules": [
    {"name":"A","module_short":"a","namespace":"A\\","path":"Modules/A/src/","depends_on":["B"],"owns_prefixes":[],"owns_tables":[],"not_owned":[],"packages":[]},
    {"name":"B","module_short":"b","namespace":"B\\","path":"Modules/B/src/","depends_on":["A"],"owns_prefixes":[],"owns_tables":[],"not_owned":[],"packages":[]}
  ]
}
```
MD;

    $violations = ModuleTreeConsistency::dependencyOrderViolations(
        registry: ModuleRegistryReader::fromMarkdown($markdown),
    );

    expect($violations)->not->toBeEmpty()
        ->and($violations[0])->toContain('depends on');
});

it('reports a depends_on pointing at an unknown module', function (): void {
    $markdown = <<<'MD'
```json
{
  "modules": [
    {"name":"A","module_short":"a","namespace":"A\\","path":"Modules/A/src/","depends_on":["Missing"],"owns_prefixes":[],"owns_tables":[],"not_owned":[],"packages":[]}
  ]
}
```
MD;

    $violations = ModuleTreeConsistency::dependencyOrderViolations(
        registry: ModuleRegistryReader::fromMarkdown($markdown),
    );

    expect($violations)->toContain('A depends on unknown Missing');
});
