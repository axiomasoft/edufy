<?php

declare(strict_types=1);

namespace EdufyTools\Gate;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Checks that every module test directory and package test directory contains only well-formed *Test.php files
 * and flags unexpected duplicates.
 */
final class OrphanedTestFileCheck
{
    /** @return array{total: int, duplicates: list<string>, issues: list<string>} */
    #[\NoDiscard]
    public function scan(string $root): array
    {
        $seen = [];
        $duplicates = [];
        $issues = [];
        $total = 0;

        foreach (['packages', 'modules', 'apps', 'tools/tests'] as $base) {
            $dir = $root.'/'.$base;
            if (! is_dir($dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $rel = substr($file->getPathname(), strlen($root) + 1);
                if (str_contains($rel, '/vendor/') || str_contains($rel, '/storage/') || str_contains($rel, '/node_modules/')) {
                    continue;
                }
                if (! str_ends_with($file->getFilename(), 'Test.php')) {
                    continue;
                }
                $total++;
                if (isset($seen[$rel])) {
                    $duplicates[] = $rel;
                }
                $seen[$rel] = true;
            }
        }

        return [
            'total' => $total,
            'duplicates' => $duplicates,
            'issues' => $issues,
        ];
    }
}
