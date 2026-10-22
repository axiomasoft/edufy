<?php

declare(strict_types=1);

use EdufyTools\StaticArch\File;

// Shared LOGIN roles (<svc>_runtime/_maintenance) live across a test run: a test that rotates their password to a
// literal breaks every later test using the provisioned secret (990b6917, LifecycleCoordinationTest). Tests must
// re-assert the provisioned EDUFY_TEST_OWNER_PASSWORD instead.
it('rejects ALTER ROLE ... PASSWORD with a literal secret in tests', function (): void {
    $violations = [];
    foreach (['modules', 'packages', 'apps'] as $root) {
        foreach (File::allFiles(base_path($root)) as $file) {
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php' || str_contains($path, '/vendor/') || ! str_contains($path, '/tests/')) {
                continue;
            }
            if (preg_match("/ALTER\s+ROLE\s+\w+\s+(WITH\s+)?PASSWORD\s+'/i", File::get($path)) === 1) {
                $violations[] = $path;
            }
        }
    }
    expect($violations)->toBe([]);
});
