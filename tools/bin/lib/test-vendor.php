<?php

declare(strict_types=1);

namespace EdufyTools;

require_once __DIR__.'/vendor-sync.php';
require_once __DIR__.'/timing.php';

/** Existing suite setup may reinstall from its current lock for changed path-package manifests. */
final class VendorSetupRequired extends \RuntimeException {}

/** Offline preflight for one app, without loading its potentially stale autoloader. */
function testVendorSync(string $root, string $service, ?callable $dumpAutoload = null, array &$prepared = []): void
{
    try {
        $prepared = [];
        if (preg_match('/^[a-z][a-z0-9_-]*$/D', $service) !== 1 || realpath($root) === false) {
            throw new \RuntimeException('invalid checkout or service');
        }
        $root = realpath($root);
        $app = $root.'/apps/'.$service;
        $vendor = $app.'/vendor';
        foreach ([$app, $vendor, $vendor.'/composer'] as $directory) {
            if (realpath($directory) !== $directory || ! is_dir($directory)) {
                throw new \RuntimeException('missing or linked directory: '.$directory);
            }
        }
        $lockFile = sys_get_temp_dir().'/edufy-vendor-preflight-'.hash('sha256', $app).'.lock';
        $lockHandle = @fopen($lockFile, 'c');
        if (! is_resource($lockHandle) || ! flock($lockHandle, LOCK_EX)) {
            if (is_resource($lockHandle)) {
                fclose($lockHandle);
            }
            throw new \RuntimeException('cannot acquire vendor preflight lock for '.$service);
        }
        try {
            $lock = testVendorJson($app.'/composer.lock');
            $installed = testVendorJson($vendor.'/composer/installed.json')['packages'] ?? null;
            if (! is_array($installed)) {
                throw new \RuntimeException('invalid installed.json packages');
            }
            $locked = [];
            if (! is_array($lock['packages'] ?? null) || ! is_array($lock['packages-dev'] ?? [])) {
                throw new \RuntimeException('invalid composer.lock packages');
            }
            foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
                if (! is_array($package) || ! is_string($package['name'] ?? null)) {
                    throw new \RuntimeException('invalid composer.lock package');
                }
                $locked[$package['name']] = $package;
            }
            $plans = [];
            foreach ($installed as $package) {
                $name = $package['name'] ?? '';
                if (! is_string($name) || preg_match('~^[a-z0-9_.-]+/[a-z0-9_.-]+$~D', $name) !== 1
                    || in_array('.', explode('/', $name), true) || in_array('..', explode('/', $name), true)) {
                    throw new \RuntimeException('invalid installed package name');
                }
                foreach (['version', 'dist', 'autoload'] as $key) {
                    if (! isset($locked[$name]) || ($package[$key] ?? null) != ($locked[$name][$key] ?? null)) {
                        throw new \RuntimeException('installed metadata differs from composer.lock: '.$name.'; set up dependencies explicitly');
                    }
                }
                unset($locked[$name]);
                if (($package['dist']['type'] ?? null) !== 'path') {
                    continue;
                }
                $url = $package['dist']['url'] ?? '';
                $source = is_string($url) && $url !== '' ? realpath($app.'/'.$url) : false;
                if ($source === false || ! (str_starts_with($source, $root.'/modules/'.$service.'/')
                    || str_starts_with($source, $root.'/packages/') || str_starts_with($source, $root.'/.private/'))) {
                    throw new \RuntimeException('path source is missing or outside this checkout/service: '.$name);
                }
                $target = $vendor.'/'.$name;
                if (realpath(dirname($target)) !== dirname($target)) {
                    throw new \RuntimeException('missing or linked vendor namespace: '.$name);
                }
                $manifest = testVendorJson($source.'/composer.json');
                if (($manifest['name'] ?? null) !== $name) {
                    throw new \RuntimeException('source package name differs: '.$name);
                }
                if (is_link($target) && realpath($target) !== $source) {
                    throw new \RuntimeException('vendor link does not point to this checkout source: '.$name);
                }
                // A changed package manifest needs an explicit dependency setup, never an automatic install.
                if (testVendorJson($target.'/composer.json') != $manifest) {
                    throw new VendorSetupRequired('package composer.json changed: '.$name.'; set up dependencies explicitly');
                }
                foreach (['require', 'conflict', 'replace', 'provide', 'autoload', 'extra'] as $key) {
                    if (($manifest[$key] ?? []) != ($package[$key] ?? [])) {
                        throw new \RuntimeException('package metadata changed: '.$name.' ('.$key.'); set up dependencies explicitly');
                    }
                }
                if (is_link($target)) {
                    continue; // Correct Composer symlinks already execute this checkout's source.
                }
                if (realpath($target) !== $target) {
                    throw new \RuntimeException('missing or linked vendor package: '.$name);
                }
                testVendorRegular($source.'/.gitattributes', true);
                $excludes = array_merge(['/vendor/', '/node_modules/', '/.git/'], \vendorMirrorExcludes($source));
                $from = testVendorTree($source, $excludes);
                $prepared[$name] = ['source' => $source, 'target' => $target, 'entries' => $from];
                $to = testVendorTree($target, $excludes);
                $copy = array_keys(array_diff_assoc($from, $to));
                $remove = array_keys(array_diff_key($to, $from));
                if ($copy !== [] || $remove !== []) {
                    $plans[] = compact('name', 'source', 'target', 'from', 'to', 'copy', 'remove');
                }
            }
            if ($locked !== []) {
                throw new \RuntimeException('vendor is missing locked packages; set up dependencies with dev requirements explicitly');
            }
            $pending = $vendor.'/.edufy-test-autoload-pending';
            testVendorRegular($pending, true);
            $rebuild = is_file($pending);
            foreach ($plans as $plan) {
                $rebuild = $rebuild || $plan['remove'] !== [] || array_diff_key($plan['from'], $plan['to']) !== [];
            }
            if ($rebuild) {
                // Composer writes generated files in place: reject links/hardlinks before invoking it.
                testVendorTree($vendor.'/composer', []);
                testVendorRegular($vendor.'/autoload.php');
                testVendorWrite($pending, "offline autoload rebuild required\n");
            }
            foreach ($plans as $plan) {
                // Remove deepest paths first, including file/directory replacements.
                $remove = array_unique(array_merge($plan['remove'], array_keys(array_filter($plan['to'],
                    static fn (string $value, string $path): bool => isset($plan['from'][$path])
                        && ($value === 'dir') !== ($plan['from'][$path] === 'dir'), ARRAY_FILTER_USE_BOTH))));
                usort($remove, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
                foreach ($remove as $path) {
                    $file = $plan['target'].'/'.$path;
                    if (! ($plan['to'][$path] === 'dir' ? @rmdir($file) : @unlink($file))) {
                        throw new \RuntimeException('cannot remove '.$file);
                    }
                }
                foreach ($plan['copy'] as $path) {
                    $file = $plan['target'].'/'.$path;
                    if ($plan['from'][$path] === 'dir') {
                        if (! is_dir($file) && ! @mkdir($file, 0775)) {
                            throw new \RuntimeException('cannot create '.$file);
                        }
                    } else {
                        $contents = file_get_contents($plan['source'].'/'.$path);
                        if ($contents === false || hash('sha256', $contents) !== $plan['from'][$path]) {
                            throw new \RuntimeException('source changed during preflight; retry: '.$path);
                        }
                        testVendorWrite($file, $contents, fileperms($plan['source'].'/'.$path) & 0777);
                    }
                }
                echo "test: {$service}: synced {$plan['name']}\n";
            }
            if ($rebuild) {
                $dumpAutoload ??= static function () use ($app): int {
                    $process = proc_open(['composer', '--no-plugins', '--no-scripts', '--no-interaction',
                        'dump-autoload', '--optimize', '--quiet'], [STDIN, STDOUT, STDERR], $pipes, $app,
                        array_merge(getenv(), ['COMPOSER_DISABLE_NETWORK' => '1']));

                    return is_resource($process) ? proc_close($process) : 1;
                };
                if (timingSpan('vendor.autoload', $dumpAutoload, true) !== 0 || ! @unlink($pending)) {
                    throw new \RuntimeException('offline composer dump-autoload failed; retry after fixing the tools environment');
                }
            }
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    } catch (\RuntimeException $error) {
        $type = $error instanceof VendorSetupRequired ? VendorSetupRequired::class : \RuntimeException::class;
        throw new $type("vendor preflight {$service}: ".$error->getMessage()
            .'; no install was attempted. Check vendor ownership and EDUFY_TOOLS_UID/EDUFY_TOOLS_GID (rootless Docker may need 0:0).', 0, $error);
    }
}

/** Refuse indirection before opening a metadata file or writing generated output. */
function testVendorRegular(string $path, bool $optional = false): void
{
    clearstatcache(true, $path);
    if (is_link($path) || (file_exists($path) && (! is_file($path) || (lstat($path)['nlink'] ?? 0) !== 1))
        || (! $optional && ! is_file($path))) {
        throw new \RuntimeException('missing, linked or non-regular file: '.$path);
    }
}

function testVendorJson(string $path): array
{
    testVendorRegular($path);
    try {
        $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    } catch (\JsonException $error) {
        throw new \RuntimeException('invalid JSON: '.$path, 0, $error);
    }
    if (! is_array($json)) {
        throw new \RuntimeException('invalid JSON object: '.$path);
    }

    return $json;
}

/** Sorted relative paths => content hashes (or dir); no timestamp or cross-checkout cache. */
function testVendorTree(string $directory, array $excludes): array
{
    return timingSpan('vendor.hash', static fn (): array => testVendorTreeUntimed($directory, $excludes));
}

function testVendorTreeUntimed(string $directory, array $excludes): array
{
    $files = [];
    $visit = static function (string $relative) use (&$visit, &$files, $directory, $excludes): void {
        foreach (new \FilesystemIterator($directory.($relative === '' ? '' : '/'.$relative), \FilesystemIterator::SKIP_DOTS) as $file) {
            $path = ($relative === '' ? '' : $relative.'/').$file->getFilename();
            foreach ($excludes as $pattern) {
                if (str_ends_with($pattern, '/') && ! $file->isDir()) {
                    continue;
                }
                $anchored = str_starts_with($pattern, '/');
                $pattern = trim($pattern, '/');
                if (fnmatch($pattern, $path, FNM_PATHNAME) || (! $anchored && fnmatch($pattern, $file->getFilename()))) {
                    continue 2;
                }
            }
            if ($file->isLink()) {
                throw new \RuntimeException('linked package entry: '.$file->getPathname());
            }
            if ($file->isDir()) {
                $files[$path] = 'dir';
                $visit($path);
            } else {
                testVendorRegular($file->getPathname());
                $hash = hash_file('sha256', $file->getPathname());
                if ($hash === false) {
                    throw new \RuntimeException('cannot hash '.$file->getPathname());
                }
                $files[$path] = $hash;
            }
        }
    };
    $visit('');
    ksort($files);

    return $files;
}

/** Atomic replacement avoids changing file ownership or touching another inode via a copied hardlink. */
function testVendorWrite(string $path, string $contents, int $mode = 0644): void
{
    testVendorRegular($path, true);
    $temporary = @tempnam(dirname($path), '.edufy-sync-');
    if ($temporary === false || dirname($temporary) !== dirname($path)) {
        if ($temporary !== false) {
            @unlink($temporary);
        }
        throw new \RuntimeException('cannot write directory: '.dirname($path));
    }
    try {
        if (file_put_contents($temporary, $contents) !== strlen($contents) || ! chmod($temporary, $mode) || ! @rename($temporary, $path)) {
            throw new \RuntimeException('cannot replace '.$path);
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}
