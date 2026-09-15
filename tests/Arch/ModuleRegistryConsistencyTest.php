<?php

use Illuminate\Support\Facades\File;

function moduleRegistry(): array
{
    $map = File::get(base_path('docs/03_Dev/design/19_MODULE_MAP.md'));
    preg_match('/```json\s*(\{.*?\})\s*```/s', $map, $matches);

    return json_decode($matches[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
}

it('keeps the module registry, PSR-4 entries, directories and Deptrac module layers aligned', function (): void {
    $registry = moduleRegistry()['modules'];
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
    $modules = moduleRegistry()['modules'];
    $positions = array_flip(array_column($modules, 'name'));

    foreach ($modules as $module) {
        foreach ($module['depends_on'] as $dependency) {
            expect($positions[$dependency])->toBeLessThan($positions[$module['name']]);
        }
    }
});
