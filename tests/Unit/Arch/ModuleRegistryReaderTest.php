<?php

declare(strict_types=1);

use Platform\Application\Registry\ModuleRegistryReader;

it('loads the project module map', function (): void {
    $reader = ModuleRegistryReader::fromProjectMap();

    expect($reader->moduleNames())->toHaveCount(21)
        ->and($reader->hasModule('Clubs'))->toBeTrue();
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
    {"name":"SchoolOrg","module_short":"schoolorg","namespace":"SchoolOrg\\","path":"Modules/SchoolOrg/src/","depends_on":[],"owns_prefixes":["org_"],"owns_tables":["org_schools"],"not_owned":["org_clubs"],"packages":[]},
    {"name":"Clubs","module_short":"clubs","namespace":"Clubs\\","path":"Modules/Clubs/src/","depends_on":[],"owns_prefixes":[],"owns_tables":["org_clubs"],"not_owned":[],"packages":[]}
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
