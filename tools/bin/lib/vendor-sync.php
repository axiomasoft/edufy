<?php

declare(strict_types=1);

require_once __DIR__.'/timing.php';

/*
 * Fast vendor sync for intermediate runs (incremental mirror sync). The path packages of apps/<service> (installed.json, dist type
 * path) are rsynced into their vendor copies — byte-identical to composer's path mirror. A real `composer install` is
 * still required (exit code 2) when: no vendor, the app composer.lock changed since the last install/sync (sha marker),
 * or a package composer.json changed. Added/removed files → `composer dump-autoload -o` (classmap). --full keeps the
 * fresh composer install for every app.
 *
 * Returns: 0 synced (vendor current), 2 composer install needed, 1 error. $dumpAutoload is called when files were
 * added or removed.
 */
function vendorSync(string $root, string $service, callable $dumpAutoload): int
{
    $app = "{$root}/apps/{$service}";
    $installed = "{$app}/vendor/composer/installed.json";
    $marker = "{$app}/vendor/.edufy-lock.sha256";
    $lock = "{$app}/composer.lock";
    if (! is_file($installed) || ! is_file($lock) || ! is_file($marker) || trim((string) file_get_contents($marker)) !== hash_file('sha256', $lock)) {
        return 2;
    }
    $packages = json_decode((string) file_get_contents($installed), true, flags: JSON_THROW_ON_ERROR)['packages'] ?? [];
    $structural = false;
    foreach ($packages as $package) {
        if (($package['dist']['type'] ?? null) !== 'path') {
            continue;
        }
        $source = realpath("{$app}/".$package['dist']['url']);
        $target = "{$app}/vendor/".$package['name'];
        if ($source === false || ! is_dir($target)) {
            return 2;
        }
        $out = [];
        $excludes = '';
        foreach (vendorMirrorExcludes($source) as $pattern) {
            $excludes .= ' --exclude='.escapeshellarg($pattern);
        }
        exec('rsync -a --delete -i --exclude=/vendor/ --exclude=/node_modules/'.$excludes.' '.escapeshellarg($source.'/').' '.escapeshellarg($target.'/').' 2>&1', $out, $rc);
        if ($rc !== 0) {
            fwrite(STDERR, "vendor-sync: rsync failed for {$package['name']}\n");

            return 1;
        }
        foreach ($out as $line) {
            if (preg_match('/ composer\.json$/', $line) === 1 && preg_match('/^[>c]f/', $line) === 1) {
                return 2;
            }
            if (str_starts_with($line, '*deleting') || preg_match('/^[>c]f\+{5,}/', $line) === 1) {
                $structural = true;
            }
        }
    }

    return $structural && \EdufyTools\timingSpan('vendor.autoload', $dumpAutoload, true) !== 0 ? 1 : 0;
}

/**
 * Composer's path mirror honours the package's export-ignore (.gitattributes) and composer.json archive.exclude; the
 * rsync copy must skip the same paths to stay byte-identical (verified against a fresh composer mirror of every app).
 *
 * @return list<string> rsync exclude patterns
 */
function vendorMirrorExcludes(string $source): array
{
    $patterns = [];
    if (is_file("{$source}/.gitattributes")) {
        foreach (file("{$source}/.gitattributes", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            if (count($parts) > 1 && in_array('export-ignore', array_slice($parts, 1), true)) {
                $patterns[] = $parts[0];
            }
        }
    }
    $composer = json_decode((string) @file_get_contents("{$source}/composer.json"), true);
    foreach ((is_array($composer) ? ($composer['archive']['exclude'] ?? []) : []) as $pattern) {
        if (is_string($pattern)) {
            $patterns[] = $pattern;
        }
    }

    return array_values(array_unique($patterns));
}

function vendorMarkInstalled(string $root, string $service): void
{
    $lock = "{$root}/apps/{$service}/composer.lock";
    if (is_file($lock) && is_dir("{$root}/apps/{$service}/vendor")) {
        file_put_contents("{$root}/apps/{$service}/vendor/.edufy-lock.sha256", hash_file('sha256', $lock)."\n");
    }
}

/** Cheap pre-test check: every path package's vendor copy is identical to its source (rsync dry-run). 0 ok, 1 drift. */
function vendorCheck(string $root, string $service): int
{
    $app = "{$root}/apps/{$service}";
    $installed = "{$app}/vendor/composer/installed.json";
    if (! is_file($installed)) {
        return 1;
    }
    $drift = 0;
    foreach (json_decode((string) file_get_contents($installed), true, flags: JSON_THROW_ON_ERROR)['packages'] ?? [] as $package) {
        if (($package['dist']['type'] ?? null) !== 'path') {
            continue;
        }
        $source = realpath("{$app}/".$package['dist']['url']);
        $excludes = '';
        foreach (vendorMirrorExcludes((string) $source) as $pattern) {
            $excludes .= ' --exclude='.escapeshellarg($pattern);
        }
        $out = [];
        exec('rsync -anc --delete -i --exclude=/vendor/ --exclude=/node_modules/'.$excludes.' '.escapeshellarg($source.'/').' '.escapeshellarg("{$app}/vendor/{$package['name']}/").' 2>&1', $out, $rc);
        $out = array_values(array_filter($out, fn (string $line): bool => ! preg_match('/^\.d/', $line)));
        if ($rc !== 0 || $out !== []) {
            fwrite(STDERR, "vendor-check {$service}: {$package['name']} differs from source: ".implode('; ', array_slice($out, 0, 5))."\n");
            $drift = 1;
        }
    }

    return $drift;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    // vendor-sync.php sync|mark <service> [dump-command]  (used by tools/bin/gate install_app)
    [$_, $mode, $service] = $argv + [null, null, null];
    $root = dirname(__DIR__, 3);
    if ($mode === 'sync' && end($argv) === '--strict') {
        require_once __DIR__.'/suite-vendor.php';
        $dump = $argv[3] ?? null;
        exit(\EdufyTools\suiteVendorSync($root, (string) $service, static function () use ($dump): int {
            if ($dump === null) {
                return 1;
            }
            passthru($dump, $exit);

            return $exit;
        }));
    }
    if ($mode === 'check') {
        exit(vendorCheck($root, (string) $service));
    }
    if ($mode === 'mark') {
        vendorMarkInstalled($root, (string) $service);
        exit(0);
    }
    $dump = $argv[3] ?? null;
    exit(vendorSync($root, (string) $service, static function () use ($dump): int {
        if ($dump === null) {
            return 1;
        }
        passthru($dump, $rc);

        return $rc;
    }));
}
