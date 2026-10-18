<?php

declare(strict_types=1);

/*
 * A module's tests may use test namespaces only of itself and modules in its composer require closure.
 * The active ledger retains the exact historical dependency exemption union, including formerly pending files.
 * Changing that union is a separate owning policy change, not a consequence of a file's current disposition.
 */
require_once dirname(__DIR__, 2).'/bin/lib/test-ledger.php';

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

    $ledger = json_decode((string) file_get_contents(base_path('architecture/ledger/test-migration.json')), true, flags: JSON_THROW_ON_ERROR);
    $exempt = array_fill_keys(EdufyTools\decodeTestLedger($ledger)['dependency_scan_exempt_files'], true);

    $violations = [];
    foreach ($modules as $name => $module) {
        $allowed = array_map(fn (string $n): string => $modules[$n]['tests'], array_keys($closure($name)));
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module['dir'].'/tests', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen(base_path()) + 1);
            if (isset($exempt[$relative])) {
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
