<?php

declare(strict_types=1);

namespace EdufyTools;

use RuntimeException;

const AST_FACT_SECTIONS = [
    'wire_handlers',
    'container_bindings',
    'table_accesses',
    'call_edges',
    'capability_uses',
    'rls_migrations',
    'azguard_permissions',
    'tariff_gates',
    'mcp_tool_bindings',
];

function astFactsManifest(string $path): array
{
    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

/** Installed package prefixes and all production app roots, mapped to workspace-relative paths. */
function buildVendorMirrorMap(string $root, array $serviceMeta): array
{
    $id = $serviceMeta['id'];
    $app = "apps/{$id}";
    $map = [];
    foreach ($serviceMeta['modules'] as $module) {
        $dir = "modules/{$id}/{$module}";
        $package = astFactsManifest("{$root}/{$dir}/composer.json")['name'];
        $map["{$root}/{$app}/vendor/{$package}/"] = $dir.'/';
    }
    if (($serviceMeta['app_providers'] ?? []) !== [] || $serviceMeta['kind'] === 'bff') {
        $manifest = astFactsManifest("{$root}/{$app}/composer.json");
        foreach (array_merge(['app', 'src'], array_values($manifest['autoload']['psr-4'] ?? [])) as $dirs) {
            foreach ((array) $dirs as $dir) {
                $relative = rtrim($app.'/'.trim($dir, '/'), '/').'/';
                if (is_dir($root.'/'.$relative)) {
                    $map[$root.'/'.$relative] = $relative;
                }
            }
        }
    }

    return $map;
}

/** Map every analysis input directory to the corresponding tracked source directory. */
function astFactsSourceRoots(string $root, array $map): array
{
    $paths = [];
    foreach ($map as $installed => $relative) {
        if (str_starts_with($relative, 'apps/')) {
            $paths[rtrim($installed, '/')] = rtrim($relative, '/');

            continue;
        }
        $autoload = astFactsManifest($root.'/'.$relative.'composer.json')['autoload']['psr-4'] ?? [];
        foreach (array_merge(['src'], array_values($autoload)) as $dirs) {
            foreach ((array) $dirs as $dir) {
                $dir = trim($dir, '/');
                if (is_dir($root.'/'.$relative.$dir)) {
                    $paths[rtrim($installed.$dir, '/')] = rtrim($relative.$dir, '/');
                }
            }
        }
    }

    return $paths;
}

function astFactsPhpFiles(string $dir): iterable
{
    $entries = scandir($dir, SCANDIR_SORT_NONE);
    if ($entries === false) {
        throw new RuntimeException("Cannot enumerate {$dir}");
    }
    foreach ($entries as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir.'/'.$name;
        if (str_ends_with($name, '.php') && is_file($path)) {
            yield $path;
        } elseif (! is_link($path) && is_dir($path)) {
            yield from astFactsPhpFiles($path);
        }
    }
}

/** @param array<string,string> $files Logical path => path to the bytes to hash. */
function astFactsFileHashes(array $files): array
{
    // On large inventories, overlap three bounded coreutils batches with the PHP reader.
    // Small services and hosts without GNU sha256sum use the same SHA-256 inputs in-process.
    $batches = [];
    if (count($files) >= 128 && PHP_OS_FAMILY === 'Linux' && function_exists('popen') && is_executable('/usr/bin/sha256sum')) {
        // Spread adjacent files (including the two large locks) across the four readers.
        $i = 0;
        foreach ($files as $relative => $path) {
            $batches[$i++ % 4][$relative] = $path;
        }
        $files = array_pop($batches);
    }
    $workers = [];
    $hashes = [];
    try {
        foreach ($batches as $batch) {
            $command = 'exec /usr/bin/sha256sum -z -- '.implode(' ', array_map('escapeshellarg', $batch));
            // A shell command is a single exec argument and is limited to 128 KiB on Linux.
            $pipe = strlen($command) < 120000 ? popen($command, 'r') : false;
            if ($pipe === false) {
                $files += $batch;
            } else {
                $workers[] = [$pipe, $batch];
            }
        }
        foreach ($files as $relative => $path) {
            $bytes = file_get_contents($path);
            if ($bytes === false || ($digest = openssl_digest($bytes, 'sha256')) === false) {
                throw new RuntimeException("Cannot fingerprint {$relative}");
            }
            $hashes[$relative] = $digest;
        }
        foreach ($workers as [$pipe, $batch]) {
            $output = stream_get_contents($pipe);
            $records = explode("\0", $output);
            if (pclose($pipe) !== 0 || array_pop($records) !== '' || count($records) !== count($batch)) {
                throw new RuntimeException('Incomplete SHA-256 batch');
            }
            // GNU zero mode preserves filenames verbatim, including backslashes and newlines.
            $i = 0;
            foreach ($batch as $relative => $path) {
                $record = $records[$i++];
                $digest = substr($record, 0, 64);
                if (substr($record, 64) !== '  '.$path || strlen($digest) !== 64 || ! ctype_xdigit($digest)) {
                    throw new RuntimeException("Invalid SHA-256 record for {$relative}");
                }
                $hashes[$relative] = $digest;
            }
        }
    } finally {
        foreach ($workers as [$pipe]) {
            if (is_resource($pipe)) {
                pclose($pipe);
            }
        }
    }

    return $hashes;
}

function astFactsDigest(array $hashes): string
{
    ksort($hashes, SORT_STRING);
    $hash = hash_init('sha256');
    foreach ($hashes as $relative => $digest) {
        hash_update($hash, $relative."\0".$digest."\n");
    }

    return hash_final($hash);
}

function astFactsFingerprints(string $root, string $service): array
{
    $manifest = "apps/{$service}/service.json";
    $meta = astFactsManifest($root.'/'.$manifest);
    $sources = [];
    $config = [$manifest, 'tools/phpstan/ast-facts.neon'];
    foreach (glob("{$root}/modules/{$service}/*/composer.json") as $file) {
        $config[] = substr($file, strlen($root) + 1);
    }
    foreach (astFactsSourceRoots($root, buildVendorMirrorMap($root, $meta)) as $dir) {
        foreach (astFactsPhpFiles($root.'/'.$dir) as $path) {
            $sources[substr($path, strlen($root) + 1)] = $path;
        }
    }
    $vendor = ["apps/{$service}/composer.lock", 'tools/composer.lock'];
    $files = $sources;
    foreach ([...$config, ...$vendor] as $relative) {
        $files[$relative] = $root.'/'.$relative;
    }
    $hashes = astFactsFileHashes($files);

    return [
        'sources_sha256' => astFactsDigest(array_intersect_key($hashes, $sources)),
        'config_sha256' => astFactsDigest(array_intersect_key($hashes, array_flip($config))),
        'vendor_sha256' => astFactsDigest(array_intersect_key($hashes, array_flip($vendor))),
    ];
}

function astFactsFreshness(string $root, string $service, ?string $factsPath = null): array
{
    $factsPath ??= "{$root}/architecture/generated/ast-facts/{$service}.json";
    if (! is_file($factsPath)) {
        return ['status' => 'missing', 'fresh' => false];
    }
    // The atomic exporter puts metadata before coverage. Decode just that JSON object on
    // the hot path, even when the service has several megabytes of edges. Other layouts
    // (including minified v1 documents) fall back to the regular decoder.
    $prefix = file_get_contents($factsPath, length: 8192);
    $end = strpos($prefix, ",\n    \"coverage\":");
    $facts = $end === false ? null : json_decode(substr($prefix, 0, $end).'}', true);
    $facts ??= json_decode(file_get_contents($factsPath), true);
    $fresh = ($facts['schema_version'] ?? null) === 'edufy.ast-facts.v1' && ($facts['service'] ?? null) === $service;
    if ($fresh) {
        foreach (astFactsFingerprints($root, $service) as $key => $current) {
            if (($facts['fingerprints'][$key] ?? null) !== $current) {
                $fresh = false;
                break;
            }
        }
    }

    return ['status' => $fresh ? 'fresh' : 'stale', 'fresh' => $fresh];
}

function astFactsWrite(string $path, array $data): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    $dir = dirname($path);
    if (! is_dir($dir) && ! mkdir($dir, 0777, true) && ! is_dir($dir)) {
        throw new RuntimeException("Cannot create {$dir}");
    }
    $tmp = tempnam($dir, '.ast-facts-');
    if ($tmp === false) {
        throw new RuntimeException("Cannot stage {$path}");
    }
    try {
        if (file_put_contents($tmp, $json) !== strlen($json) || ! chmod($tmp, 0666 & ~umask()) || ! rename($tmp, $path)) {
            throw new RuntimeException("Cannot publish {$path}");
        }
    } finally {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }
}

/** A rejected run leaves the previous destination intact and returns its partial coverage for diagnostics. */
function finalizeAstFacts(array $staging, array $runMeta, string $destination, bool $allowPartial = false): array
{
    $empty = array_fill_keys([...AST_FACT_SECTIONS, 'gaps'], []);
    $valid = ($staging['service'] ?? null) === $runMeta['service'];
    foreach ($empty as $key => $_) {
        $valid = $valid && isset($staging[$key]) && is_array($staging[$key]) && array_is_list($staging[$key]);
    }
    $complete = $valid && $runMeta['phpstan_exit'] === 0 && $runMeta['general_errors'] === [] && ($runMeta['unknown_class_refs'] ?? 0) === 0;
    if (! $valid) {
        $staging = $empty;
        $staging['gaps'][] = ['reason' => 'missing or invalid staging document'];
    }
    $facts = [
        'schema_version' => 'edufy.ast-facts.v1',
        'service' => $runMeta['service'], 'kind' => $runMeta['kind'], 'modules' => $runMeta['modules'],
        'analyzer' => $runMeta['analyzer'], 'fingerprints' => $runMeta['fingerprints'],
        'coverage' => ['status' => $complete ? 'complete' : 'partial', 'scanned_php_files' => $runMeta['scanned_php_files'],
            'phpstan_exit' => $runMeta['phpstan_exit'], 'general_errors' => $runMeta['general_errors'], 'gaps' => $staging['gaps']],
    ];
    foreach (AST_FACT_SECTIONS as $key) {
        $facts[$key] = $staging[$key];
    }
    if ($complete || $allowPartial) {
        astFactsWrite($destination, $facts);
    }

    return $facts;
}
