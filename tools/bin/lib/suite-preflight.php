<?php

declare(strict_types=1);

require_once __DIR__.'/timing.php';

// Cheap diagnostics only: no install, chmod, daemon switch, tree hashing or automatic retry.
$root = dirname(__DIR__, 3);
$service = $argv[1];
$images = ['edufy/tools:local'];
if (($argv[2] ?? '') === '1') {
    $images[] = 'pgvector/pgvector:pg16@sha256:7b822b0aac60967beb1ea5e576b8602c94c300a157d187f385ae3e0da199b90a';
}
foreach ($images as $image) {
    $rc = \EdufyTools\timingSpan('readiness.image', static function () use ($image): int {
        exec('timeout 10 docker image inspect --format '.escapeshellarg('{{.Id}}').' '.escapeshellarg($image).' 2>/dev/null', $out, $exit);

        return $exit;
    }, true);
    if ($rc !== 0) {
        fwrite(STDERR, "preflight: missing/unavailable image {$image}; prepare it explicitly\n");
        exit(2);
    }
}
$app = $root.'/apps/'.$service;
$vendor = $app.'/vendor';
$missing = ! is_file($vendor.'/autoload.php') || ! is_file($vendor.'/composer/installed.json');
$marker = @file_get_contents($vendor.'/.edufy-lock.sha256');
$drift = ! is_file($app.'/composer.lock') || trim($marker ?: '') !== hash_file('sha256', $app.'/composer.lock');
if (! $missing && ! $drift) {
    $lock = json_decode((string) file_get_contents($app.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
    $installed = json_decode((string) file_get_contents($vendor.'/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
    $locked = array_column(array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []), null, 'name');
    foreach ($installed['packages'] ?? [] as $package) {
        $name = $package['name'] ?? '';
        foreach (['version', 'dist', 'autoload'] as $key) {
            if (! isset($locked[$name]) || ($package[$key] ?? null) != ($locked[$name][$key] ?? null)) {
                fwrite(STDERR, "preflight: {$service} installed metadata differs from lock: {$name}; explicit dependency setup required before PG startup\n");
                exit(2);
            }
        }
        unset($locked[$name]);
    }
    if ($locked !== []) {
        fwrite(STDERR, "preflight: {$service} partial vendor; explicit dependency setup with dev requirements required\n");
        exit(2);
    }
}
foreach ([$root.'/storage/hybrid', is_dir($vendor) ? $vendor : $app] as $dir) {
    if (! is_writable($dir)) {
        fwrite(STDERR, "preflight: host cannot write {$dir}; check UID and ownership\n");
        exit(2);
    }
}
printf("preflight: %s vendor=%s lock=%s install=%s tools_uid=%s:%s host_uid=%s; container write access is checked by setup\n",
    $service, $missing ? 'missing' : 'present', $drift ? 'drift/missing-marker' : 'current',
    $missing || $drift ? 'needed' : 'not-predicted', getenv('EDUFY_TOOLS_UID'), getenv('EDUFY_TOOLS_GID'), posix_geteuid());
