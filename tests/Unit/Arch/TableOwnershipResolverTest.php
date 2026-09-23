<?php

declare(strict_types=1);

use Platform\Application\Registry\ModuleRegistryReader;
use Tests\Arch\Rules\TableOwnershipResolver;

it('allows a module to access its exact and prefix-owned tables', function (): void {
    $resolver = TableOwnershipResolver::forProjectMap();

    expect($resolver->tableAccessViolation('Identity', 'users'))->toBeNull()
        ->and($resolver->tableAccessViolation('Billing', 'bil_accounts'))->toBeNull()
        ->and($resolver->tableAccessViolation('Journal', 'jrn_marks'))->toBeNull();
});

it('rejects foreign and unowned tables for a module', function (): void {
    $resolver = TableOwnershipResolver::forProjectMap();

    expect($resolver->tableAccessViolation('Journal', 'users'))->toContain('Identity')
        ->and($resolver->tableAccessViolation('Messenger', 'org_schools'))->toContain('SchoolOrg');
});

it('respects not_owned exclusions on prefix modules', function (): void {
    $resolver = TableOwnershipResolver::forProjectMap();

    expect($resolver->ownerOfTable('org_clubs'))->toBe('Clubs')
        ->and($resolver->tableAccessViolation('SchoolOrg', 'org_clubs'))->toContain('not owned');
});

it('flags unregistered modules', function (): void {
    $resolver = new TableOwnershipResolver(ModuleRegistryReader::fromProjectMap());

    expect($resolver->tableAccessViolation('NotAModule', 'users'))->toContain('not registered');
});

it('rejects ambiguous ownership in fixture registries', function (): void {
    $markdown = <<<'MD'
```json
{
  "modules": [
    {"name":"A","module_short":"a","namespace":"A\\","path":"Modules/A/src/","depends_on":[],"owns_prefixes":[],"owns_tables":["shared"],"not_owned":[],"packages":[]},
    {"name":"B","module_short":"b","namespace":"B\\","path":"Modules/B/src/","depends_on":[],"owns_prefixes":[],"owns_tables":["shared"],"not_owned":[],"packages":[]}
  ]
}
```
MD;

    $reader = ModuleRegistryReader::fromMarkdown($markdown);

    expect(fn () => $reader->ownerOfTable('shared'))
        ->toThrow(LogicException::class);
});
