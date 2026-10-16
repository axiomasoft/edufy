<?php

declare(strict_types=1);

namespace EdufyTools\Probe;

use RuntimeException;

/** Actual per-file JUnit counts emitted by the canonical local service runner. */
function runnerFiles(string $root, string $service, string $output): array
{
    preg_match_all('#^test: result (storage/hybrid/local/l[a-f0-9]{10}/[A-Za-z0-9_]+[.]json)$#m', $output, $matches);
    if ($matches[1] === []) {
        throw new RuntimeException('probe: no canonical JUnit summary; headers or source declarations cannot prove runner counts');
    }
    $files = [];
    foreach (array_unique($matches[1]) as $relative) {
        $path = $root.'/'.$relative;
        if (! is_file($path)) {
            throw new RuntimeException('probe: missing runner summary '.$relative);
        }
        $summary = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (($summary['kind'] ?? null) !== 'module' || ($summary['suite'] ?? null) !== 'integration' || ! is_array($summary['files'] ?? null)) {
            throw new RuntimeException('probe: invalid runner summary '.$relative);
        }
        foreach ($summary['files'] as $file => $counts) {
            if (! is_string($file) || ! str_starts_with($file, 'modules/'.$service.'/') || ! is_array($counts)) {
                throw new RuntimeException('probe: unexpected file in runner summary '.$relative);
            }
            foreach (['passed', 'failed', 'errors', 'skipped'] as $kind) {
                if (! isset($counts[$kind]) || ! is_int($counts[$kind]) || $counts[$kind] < 0) {
                    throw new RuntimeException('probe: invalid actual counts for '.$file);
                }
            }
            if (isset($files[$file])) {
                throw new RuntimeException('probe: duplicate runner facts for '.$file);
            }
            $files[$file] = array_intersect_key($counts, array_flip(['passed', 'failed', 'errors', 'skipped']));
        }
    }

    return $files;
}

function green(array $counts): bool
{
    return $counts['passed'] > 0 && $counts['failed'] === 0 && $counts['errors'] === 0 && $counts['skipped'] === 0;
}
