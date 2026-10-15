<?php

declare(strict_types=1);

/*
 * C4.1 --full #3 (g1047423905532): Billing tests used Marketplace\Tests\Support while Billing does not require
 * Marketplace; the narrowed application suite (own require closure only) could not load it, but per-unit gates ran
 * without suites. A module's tests may use test namespaces only of itself and of modules in its composer require closure.
 * Files the test-migration ledger still marks pending:* are tracked there with their own cause and are not counted here.
 */
it('keeps module tests within their composer require closure', function (): void {
    $modules = [];
    foreach (glob(base_path('modules/*/*/composer.json')) ?: [] as $file) {
        $json = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $prefix = array_key_first($json['autoload-dev']['psr-4'] ?? []);
        if (is_string($prefix) && str_ends_with($prefix, '\\Tests\\')) {
            $modules[$json['name']] = ['dir' => dirname($file), 'tests' => $prefix, 'require' => array_keys($json['require'] ?? [])];
        }
    }
    $closure = function (string $name, array $seen = []) use (&$closure, $modules): array {
        $seen[$name] = true;
        foreach ($modules[$name]['require'] as $dep) {
            if (isset($modules[$dep]) && ! isset($seen[$dep])) {
                $seen = $closure($dep, $seen);
            }
        }

        return $seen;
    };

    $pending = [];
    $file = null;
    $ledger = json_decode((string) file_get_contents(base_path('architecture/ledger/test-migration.json')), true, flags: JSON_THROW_ON_ERROR);
    array_walk_recursive($ledger, function (mixed $value, string|int $key) use (&$pending, &$file): void {
        if ($key === 'file') {
            $file = $value;
        } elseif ($key === 'status' && is_string($value) && str_starts_with($value, 'pending:') && is_string($file)) {
            $pending[$file] = true;
        }
    });

    $violations = [];
    foreach ($modules as $name => $module) {
        $allowed = array_map(fn (string $n): string => $modules[$n]['tests'], array_keys($closure($name)));
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module['dir'].'/tests', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen(base_path()) + 1);
            if (isset($pending[$relative])) {
                continue;
            }
            preg_match_all('/^use\s+([A-Za-z]\w*\\\\Tests\\\\)/m', (string) file_get_contents($file->getPathname()), $m);
            foreach (array_unique($m[1]) as $used) {
                if (in_array($used, array_column($modules, 'tests'), true) && ! in_array($used, $allowed, true)) {
                    $violations[] = $relative.' uses '.$used.' outside its require closure';
                }
            }
        }
    }

    expect($violations)->toBe([]);
});
