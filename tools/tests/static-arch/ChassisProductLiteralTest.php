<?php

declare(strict_types=1);

use EdufyTools\StaticArch\File;

it('blocks new product literals in chassis sources', function (): void {
    $baseline = json_decode(File::get(base_path('architecture/manifests/chassis-product-literals-baseline.json')), true, flags: JSON_THROW_ON_ERROR);
    $literalPattern = '/\b('.implode('|', $baseline['tracked_literals']).')\b/i';
    $excludedLine = '~'.implode('|', $baseline['excluded_line_patterns']).'~';
    $violations = [];

    foreach (glob(base_path('packages/*/src'), GLOB_ONLYDIR) as $src) {
        foreach (File::allFiles($src) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen(base_path()) + 1);
            $counts = [];
            foreach (explode("\n", File::get($file->getPathname())) as $line) {
                if (preg_match($excludedLine, $line)) {
                    continue;
                }
                preg_match_all($literalPattern, $line, $matches);
                foreach ($matches[0] as $match) {
                    $literal = strtolower($match);
                    $counts[$literal] = ($counts[$literal] ?? 0) + 1;
                }
            }
            foreach ($counts as $literal => $count) {
                $allowed = $path === 'packages/kernel/src/Tenancy/ScopeDescriptor.php' ? 0 : ($baseline['files'][$path][$literal] ?? 0);
                if ($count > $allowed) {
                    $violations[] = "$path contains $count occurrences of $literal (allowed $allowed)";
                }
            }
        }
    }

    expect($violations)->toBeEmpty();
});
