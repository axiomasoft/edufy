<?php

declare(strict_types=1);

use Edufy\Kernel\Support\ModulePath;
use Platform\Application\Registry\ModuleRegistryReader;

it('rejects an internal import and permits a declared Contracts import', function (): void {
    $registry = ModuleRegistryReader::fromProjectMap();
    $exceptions = moduleBoundaryExceptions();

    $invalid = moduleBoundaryViolations(
        consumer: 'Journal',
        source: fixtureSource('module-boundary-invalid-internal.php'),
        registry: $registry,
        exceptions: $exceptions,
    );
    $valid = moduleBoundaryViolations(
        consumer: 'Journal',
        source: fixtureSource('module-boundary-valid-contract.php'),
        registry: $registry,
        exceptions: $exceptions,
    );
    $groupImport = moduleBoundaryViolations(
        consumer: 'Journal',
        source: fixtureSource('module-boundary-invalid-group.php'),
        registry: $registry,
        exceptions: $exceptions,
    );

    expect($invalid)->toBe([
        'Journal imports internal Contingent\\Domain\\Models\\StudentTransfer',
    ])->and($valid)->toBeEmpty()
        ->and($groupImport)->toBe([
            'Journal uses a group import; expand it for boundary attribution',
        ]);
});

it('pins every current cross-module internal import to an exact reviewed symbol', function (): void {
    $registry = ModuleRegistryReader::fromProjectMap();
    $exceptions = moduleBoundaryExceptions();
    $violations = [];

    foreach ($registry->modules() as $module) {
        // A2.2: physical module root; registry `path` stays legacy until A2.3 (no silent skip).
        $root = ModulePath::resolve(base_path(), "{$module['name']}/src");

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());

            if ($source === false) {
                throw new RuntimeException("Cannot read {$file->getPathname()}");
            }

            foreach (moduleBoundaryViolations($module['name'], $source, $registry, $exceptions) as $violation) {
                $violations[] = str_replace(base_path().'/', '', $file->getPathname()).': '.$violation;
            }
        }
    }

    sort($violations);

    expect($violations)->toBeEmpty();
});

/**
 * @return array{
 *     reverse_contracts: array<string, list<class-string>>,
 *     shared_internal: list<class-string>,
 *     legacy_internal: array<string, list<class-string>>
 * }
 */
function moduleBoundaryExceptions(): array
{
    /** @var array{
     *     reverse_contracts: array<string, list<class-string>>,
     *     shared_internal: list<class-string>,
     *     legacy_internal: array<string, list<class-string>>
     * } $exceptions
     */
    $exceptions = require __DIR__.'/../../Fixtures/Arch/module-boundary-exceptions.php';

    return $exceptions;
}

function fixtureSource(string $file): string
{
    $source = file_get_contents(__DIR__.'/../../Fixtures/Arch/'.$file);

    if ($source === false) {
        throw new RuntimeException("Cannot read fixture {$file}");
    }

    return $source;
}

/**
 * @param  array{
 *     reverse_contracts: array<string, list<class-string>>,
 *     shared_internal: list<class-string>,
 *     legacy_internal: array<string, list<class-string>>
 * }  $exceptions
 * @return list<string>
 */
function moduleBoundaryViolations(
    string $consumer,
    string $source,
    ModuleRegistryReader $registry,
    array $exceptions,
): array {
    $modules = $registry->modulesByName();
    $allowedDependencies = $modules[$consumer]['depends_on'] ?? [];
    $violations = [];

    if (preg_match('/^use\\s+[A-Z][^;]*\\{[^;]+};$/m', $source) === 1) {
        $violations[] = "{$consumer} uses a group import; expand it for boundary attribution";
    }

    preg_match_all(
        '/^use\\s+([A-Z][A-Za-z0-9]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+)(?:\\s+as\\s+[A-Za-z_][A-Za-z0-9_]*)?;$/m',
        $source,
        $matches,
    );

    foreach ($matches[1] as $import) {
        [$provider] = explode('\\', $import, 2);

        if ($provider === $consumer || ! isset($modules[$provider])) {
            continue;
        }

        $isContract = str_starts_with($import, $provider.'\\Contracts\\');

        if ($isContract) {
            $isReversePort = in_array($import, $exceptions['reverse_contracts'][$consumer] ?? [], true);

            if (! in_array($provider, $allowedDependencies, true) && ! $isReversePort) {
                $violations[] = "{$consumer} imports undeclared contract {$import}";
            }

            continue;
        }

        $isSharedInternal = in_array($provider, $allowedDependencies, true)
            && in_array($import, $exceptions['shared_internal'], true);
        $isLegacyInternal = in_array($import, $exceptions['legacy_internal'][$consumer] ?? [], true);

        if (! $isSharedInternal && ! $isLegacyInternal) {
            $violations[] = "{$consumer} imports internal {$import}";
        }
    }

    return array_values(array_unique($violations));
}
