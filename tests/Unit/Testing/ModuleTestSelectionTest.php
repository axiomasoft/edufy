<?php

declare(strict_types=1);

use Platform\Application\Registry\ModuleRegistryReader;
use Edufy\Testing\ModuleTestProcess;
use Tests\Support\ModuleTestSelection;

function moduleSelectionFixture(
    array $files,
    array $registeredPaths,
    array $ownedPaths = [],
    array $globalPaths = [],
    array $explicitConsumerPaths = [],
    array $explicitConsumers = [],
): array {
    $root = storage_path('framework/testing/module-selection-fixtures/'.bin2hex(random_bytes(6)));
    mkdir($root, 0775, true);

    foreach ($files as $path => $contents) {
        $target = $root.'/'.$path;
        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        file_put_contents($target, $contents);
    }

    $registry = ModuleRegistryReader::fromMarkdown(<<<'MD'
```json
{"modules":[
  {"name":"Alpha","module_short":"alpha","namespace":"Alpha\\\\","path":"Modules/Alpha/src/","depends_on":[],"owns_prefixes":[],"owns_tables":[],"not_owned":[],"packages":[]},
  {"name":"Beta","module_short":"beta","namespace":"Beta\\\\","path":"Modules/Beta/src/","depends_on":["Alpha"],"owns_prefixes":[],"owns_tables":[],"not_owned":[],"packages":[]}
]}
```
MD);

    return [$root, new ModuleTestSelection(
        projectRoot: $root,
        registry: $registry,
        registeredPaths: $registeredPaths,
        ownedPaths: $ownedPaths,
        globalPaths: $globalPaths,
        explicitConsumerPaths: $explicitConsumerPaths,
        explicitConsumers: $explicitConsumers,
    )];
}

it('rejects an unknown or empty module selection before execution', function (): void {
    [, $selector] = moduleSelectionFixture([], ['tests/Feature']);

    expect(fn () => $selector->select('NoSuchModule', false))
        ->toThrow(RuntimeException::class, 'Unknown MODULE=NoSuchModule');

    $selection = $selector->select('Alpha', false);

    expect($selection['status'])->toBe('no-tests')
        ->and($selection['empty_reason'])->toBe('No registered *Test.php files are attributed to the module.')
        ->and($selection['p5_gap'])->toBe('P5 must add business evidence for Alpha.');
});

it('deduplicates overlapping paths and rejects duplicate discovered IDs', function (): void {
    [, $selector] = moduleSelectionFixture([
        'tests/Feature/Alpha/AlphaTest.php' => '<?php',
    ], ['tests/Feature']);

    $selection = $selector->select('Alpha', false);

    expect($selection['paths'])->toHaveCount(1)
        ->and(fn () => ModuleTestSelection::assertUniqueIds(['A::one', 'A::one'], 'fixture'))
        ->toThrow(RuntimeException::class, 'Duplicate test IDs in fixture');
});

it('runs transaction tests before tests that reset the shared database', function (): void {
    [$root, $selector] = moduleSelectionFixture([
        'tests/Feature/Alpha/MigrationTest.php' => '<?php use Illuminate\\Foundation\\Testing\\DatabaseMigrations;',
        'tests/Feature/Alpha/TransactionTest.php' => '<?php',
        'phpunit.xml' => <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="tests/bootstrap.php" executionOrder="random">
  <testsuites><testsuite name="Feature"><directory>tests/Feature</directory></testsuite></testsuites>
</phpunit>
XML,
    ], ['tests/Feature']);

    $selection = $selector->select('Alpha', false);
    $manifest = $root.'/run/phpunit.xml';
    $selector->writeManifest($selection['paths'], $manifest, $root);

    expect(array_column($selection['paths'], 'path'))->toBe([
        'tests/Feature/Alpha/TransactionTest.php',
        'tests/Feature/Alpha/MigrationTest.php',
    ])->and(file_get_contents($manifest))->toContain('executionOrder="default"');
});

it('rejects a nonempty module test directory outside registered suites', function (): void {
    [, $selector] = moduleSelectionFixture([
        'Modules/Alpha/tests/Feature/AlphaTest.php' => '<?php',
    ], ['tests/Feature']);

    expect(fn () => $selector->select('Alpha', false))
        ->toThrow(RuntimeException::class, 'outside phpunit.xml suites');
});

it('requires explicit ownership or a global gate for cross-cutting tests', function (): void {
    [, $unowned] = moduleSelectionFixture([
        'tests/Arch/GlobalBoundaryTest.php' => '<?php',
    ], ['tests/Arch']);

    expect(fn () => $unowned->select('Alpha', false))
        ->toThrow(RuntimeException::class, 'Cross-cutting test has no owner or global gate');

    [, $global] = moduleSelectionFixture(
        ['tests/Arch/GlobalBoundaryTest.php' => '<?php'],
        ['tests/Arch'],
        globalPaths: ['tests/Arch/GlobalBoundaryTest.php' => 'fixture global gate'],
    );

    expect($global->ownershipIssues())->toBeEmpty()
        ->and($global->select('Alpha', false)['status'])->toBe('no-tests');
});

it('rejects stale ownership and consumer declarations', function (): void {
    [, $selector] = moduleSelectionFixture(
        [],
        ['tests/Feature'],
        ownedPaths: ['Alpha' => ['tests/Arch/MissingTest.php' => 'stale owner']],
        explicitConsumerPaths: ['Alpha' => ['tests/Feature/MissingConsumerTest.php' => 'stale consumer']],
    );

    expect($selector->ownershipIssues())
        ->toContain('Stale ownership path: tests/Arch/MissingTest.php.')
        ->toContain('Stale consumer path: Alpha -> tests/Feature/MissingConsumerTest.php.');
});

it('adds reverse dependencies and the documented transfer consumer once', function (): void {
    $selector = ModuleTestSelection::fromProject(base_path());
    $selection = $selector->select('Contingent', true);
    $paths = array_column($selection['paths'], 'path');

    expect(array_column($selection['consumers'], 'name'))->toContain('Notifications')
        ->and($paths)->toContain('modules/notifications/Notifications/tests/Feature/Routing/TransferConsumerContractTest.php')
        ->and(array_count_values($paths)['modules/notifications/Notifications/tests/Feature/Routing/TransferConsumerContractTest.php'])->toBe(1);
});

it('preserves a failing child exit status and output', function (): void {
    $root = storage_path('framework/testing/module-selection-process/'.bin2hex(random_bytes(6)));
    mkdir($root, 0775, true);
    $stdout = $root.'/stdout.log';
    $stderr = $root.'/stderr.log';

    $exitCode = ModuleTestProcess::run(
        command: [PHP_BINARY, '-r', 'fwrite(STDERR, "fixture failure\\n"); exit(7);'],
        workingDirectory: base_path(),
        stdoutPath: $stdout,
        stderrPath: $stderr,
    );

    expect($exitCode)->toBe(7)
        ->and(file_get_contents($stderr))->toContain('fixture failure');
});

it('compares normalized discovery and junit IDs exactly', function (): void {
    ModuleTestSelection::assertSameIds(
        ["P\\Tests\\Example::__pest_evaluable_it_preserves_idt__consents#('school_admin')", 'Tests\\ClassTest::test_does_a_thing#0'],
        ['Tests\\ClassTest::Does a thing with data set #0', 'Tests\\Example::it preserves idt_consents with data set "(\'school-admin\')"'],
    );

    expect(fn () => ModuleTestSelection::assertSameIds(['A::one'], ['A::two']))
        ->toThrow(RuntimeException::class, 'Discovery/run test ID mismatch');
});

it('compares exact discovery and runtime event IDs', function (): void {
    ModuleTestSelection::assertSameInternalIds(['B::two', 'A::one'], ['A::one', 'B::two']);

    expect(fn () => ModuleTestSelection::assertSameInternalIds(['A::one'], ['A::two']))
        ->toThrow(RuntimeException::class, 'Discovery/runtime test ID mismatch');
});
