<?php

declare(strict_types=1);

use Platform\Application\Registry\ModuleRegistryReader;

it('loads the canonical JSON module manifest through the compatible project factory', function (): void {
    $reader = ModuleRegistryReader::fromProjectMap();

    expect($reader->moduleNames())->toHaveCount(21)
        ->and($reader->hasModule('Clubs'))->toBeTrue();
});

it('rejects unsupported canonical manifest versions and malformed JSON roots', function (): void {
    foreach ([
        '{"schema_version":2,"catalog_version":1,"modules":[]}',
        '{"schema_version":1,"catalog_version":2,"modules":[]}',
        '{"schema_version":1,"catalog_version":1,"modules":[]}',
        '{"modules":[]}',
        'null',
        '[]',
        '"modules"',
        '{broken',
    ] as $json) {
        expect(fn () => ModuleRegistryReader::fromJson($json))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('keeps canonical JSON and the generated Markdown view semantically identical', function (): void {
    $canonical = ModuleRegistryReader::fromJsonFile(base_path('architecture/manifests/modules.json'));
    $view = ModuleRegistryReader::fromMarkdownFile(base_path('docs/03_Dev/design/19_MODULE_MAP.md'));

    expect($canonical->modules())->toBe($view->modules());
});

it('requires exact production table ownership and denies unregistered prefixes', function (): void {
    $reader = ModuleRegistryReader::fromProjectMap();

    expect($reader->ownerOfTable('att_files'))->toBe('Files')
        ->and($reader->ownerOfTable('chatom_channels'))->toBe('Messenger')
        ->and($reader->ownerOfTable('att_unregistered_table'))->toBeNull()
        ->and($reader->tableAccessViolation('Files', 'att_unregistered_table'))->toContain('no owner')
        ->and($reader->ownerOfTable('crs_courses'))->toBeNull();
});

it('rejects missing duplicate or unknown exact table owners', function (): void {
    $json = file_get_contents(base_path('architecture/manifests/modules.json'));
    $table = ['kind' => 'table', 'name' => 'owned_table', 'owner_module' => 'Files'];

    expect(fn () => ModuleRegistryReader::fromJson($json))
        ->toThrow(InvalidArgumentException::class);

    foreach ([
        ['schema_version' => 2, 'objects' => [$table]],
        ['schema_version' => 1, 'objects' => []],
        ['schema_version' => 1, 'objects' => [$table, $table]],
        ['schema_version' => 1, 'objects' => [array_replace($table, ['owner_module' => 'Unknown'])]],
    ] as $invalidOwnership) {
        expect(fn () => ModuleRegistryReader::fromJson($json, json_encode($invalidOwnership, JSON_THROW_ON_ERROR)))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('rejects malformed registry documents', function (): void {
    expect(fn () => ModuleRegistryReader::fromMarkdown('# no json here'))
        ->toThrow(InvalidArgumentException::class);

    $empty = <<<'MD'
```json
{"modules":[]}
```
MD;

    expect(fn () => ModuleRegistryReader::fromMarkdown($empty))
        ->not->toThrow(InvalidArgumentException::class);

    $broken = <<<'MD'
```json
{"modules":[{"name":"A","module_short":"a","namespace":"A\\","path":"Modules/A/src/"}]}
```
MD;

    expect(fn () => ModuleRegistryReader::fromMarkdown($broken))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects duplicate module names', function (): void {
    $markdown = <<<'MD'
```json
{
  "modules": [
    {"name":"A","module_short":"a","namespace":"A\\","path":"Modules/A/src/","depends_on":[],"owns_prefixes":[],"owns_tables":[],"not_owned":[],"packages":[]},
    {"name":"A","module_short":"b","namespace":"B\\","path":"Modules/B/src/","depends_on":[],"owns_prefixes":[],"owns_tables":[],"not_owned":[],"packages":[]}
  ]
}
```
MD;

    expect(fn () => ModuleRegistryReader::fromMarkdown($markdown))
        ->toThrow(InvalidArgumentException::class);
});

it('resolves prefix, exact, and not_owned ownership', function (): void {
    $markdown = <<<'MD'
```json
{
  "modules": [
    {"name":"SchoolOrg","module_short":"schoolorg","namespace":"SchoolOrg\\","path":"modules/school/SchoolOrg/src/","depends_on":[],"owns_prefixes":["org_"],"owns_tables":["org_schools"],"not_owned":["org_clubs"],"packages":[]},
    {"name":"Clubs","module_short":"clubs","namespace":"Clubs\\","path":"modules/academy/Clubs/src/","depends_on":[],"owns_prefixes":[],"owns_tables":["org_clubs"],"not_owned":[],"packages":[]}
  ]
}
```
MD;

    $reader = ModuleRegistryReader::fromMarkdown($markdown);

    expect($reader->ownerOfTable('org_schools'))->toBe('SchoolOrg')
        ->and($reader->ownerOfTable('org_clubs'))->toBe('Clubs')
        ->and($reader->tableAccessViolation('SchoolOrg', 'org_clubs'))->toContain('not owned')
        ->and($reader->tableAccessViolation('Clubs', 'org_clubs'))->toBeNull()
        ->and($reader->tableAccessViolation('Clubs', 'org_schools'))->toContain('SchoolOrg');
});

it('detects dependency cycles in registry order', function (): void {
    $reader = ModuleRegistryReader::fromProjectMap();
    $positions = array_flip($reader->moduleNames());

    foreach ($reader->modules() as $module) {
        foreach ($module['depends_on'] as $dependency) {
            expect($positions[$dependency])->toBeLessThan($positions[$module['name']]);
        }
    }
});
