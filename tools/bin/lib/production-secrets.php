<?php

declare(strict_types=1);

namespace EdufyTools;

/** Runtime directories are mounted per service. Release login files stay on the host. */
function productionSecretLayout(): array
{
    $layout = ['pgsql/POSTGRES_PASSWORD' => 'password'];
    foreach (services() as $id => $service) {
        $layout[$id.'/APP_KEY'] = 'key';
        $layout[$id.'/wire.json'] = 'wire';
        $schema = $service['db']['schema'] ?? null;
        if ($schema !== null) {
            $layout[$id.'/DB_PASSWORD'] = 'password';
            foreach (['migrator', 'maintenance'] as $kind) {
                $layout["release/{$schema}_{$kind}"] = 'password';
            }
        }
    }

    return $layout;
}

function privateSecretDirectory(string $path, bool $create, ?bool $mounted = null): string
{
    // The secrets CLI passes the root and then its immediate children through this helper.
    $mounted ??= dirname($path) === getenv('EDUFY_SECRETS_DIR') && basename($path) !== 'release';
    $components = explode('/', substr($path, 1));
    if (! str_starts_with($path, '/') || array_intersect($components, ['', '.', '..']) !== []) {
        fail('secrets: an absolute directory without symlinks is required');
    }
    // Check the existing ancestor before creating anything through it.
    $ancestor = $path;
    while (! file_exists($ancestor) && ! is_link($ancestor)) {
        $ancestor = dirname($ancestor);
    }
    if (realpath($ancestor) !== $ancestor || is_link($ancestor)) {
        fail("secrets: symlink or noncanonical directory {$ancestor}");
    }
    if ($create && ! file_exists($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
        fail("secrets: cannot create directory {$path}");
    }
    clearstatcache(true, $path);
    if (realpath($path) !== $path || ! is_dir($path)) {
        fail("secrets: {$path} must be a directory with a canonical path");
    }
    $mode = fileperms($path) & 07777;
    if ($mounted && $create && $mode === 0700) {
        // Upgrade old layouts and override the CLI's private umask on newly created mount roots.
        if (! @chmod($path, 0755)) {
            fail("secrets: cannot set runtime directory permissions for {$path}");
        }
        $mode = 0755;
    }
    $expected = $mounted ? 0755 : 0700;
    if ($mode !== $expected) {
        fail(sprintf('secrets: %s must have mode %04o', $path, $expected));
    }

    return $path;
}

function readProductionSecret(string $directory, string $relative): string
{
    $hostOnly = str_starts_with($relative, 'release/');
    $root = privateSecretDirectory($directory, false, false);
    $parent = privateSecretDirectory($root.'/'.dirname($relative), false, ! $hostOnly);
    $path = $parent.'/'.basename($relative);
    if (is_link($path) || ! is_file($path)) {
        fail("secrets: missing or unsafe secret file {$relative}");
    }
    $mode = fileperms($path) & 0777;
    if (($hostOnly && ! in_array($mode, [0400, 0600], true)) || (! $hostOnly && $mode !== 0444)) {
        fail("secrets: unsuitable permissions for {$relative}");
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '' || str_contains($raw, "\0")) {
        fail("secrets: empty or invalid secret file {$relative}");
    }

    return rtrim($raw, "\r\n");
}
