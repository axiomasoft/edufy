<?php

declare(strict_types=1);

namespace EdufyTools;

require_once __DIR__.'/test-vendor.php';

/** Fresh preparation/verification, never an installed-vendor or verdict cache. */
function suiteVendorSync(string $root, string $service, ?callable $dumpAutoload = null): int
{
    try {
        if (preg_match('/^[a-z][a-z0-9_-]*$/D', $service) !== 1 || realpath($root) !== $root) {
            throw new \RuntimeException('invalid suite vendor checkout or service');
        }
        $app = $root.'/apps/'.$service;
        if (realpath($app) !== $app || is_link($app.'/vendor') || (file_exists($app.'/vendor')
            && (! is_dir($app.'/vendor') || realpath($app.'/vendor') !== $app.'/vendor'))) {
            throw new \RuntimeException('missing or linked suite app/vendor directory');
        }
        $marker = $app.'/vendor/.edufy-lock.sha256';
        $composer = $app.'/vendor/composer';
        if (is_link($composer) || (file_exists($composer) && (! is_dir($composer) || realpath($composer) !== $composer))) {
            throw new \RuntimeException('linked or invalid vendor Composer directory');
        }
        testVendorRegular($composer.'/installed.json', true);
        testVendorRegular($app.'/vendor/autoload.php', true);
        testVendorRegular($marker, true);
        testVendorRegular($app.'/composer.lock');
        if (! is_file($app.'/vendor/composer/installed.json') || ! is_file($marker)
            || trim((string) file_get_contents($marker)) !== hash_file('sha256', $app.'/composer.lock')) {
            return 2; // Only known install-needed state authorizes the existing suite install path.
        }
        $prepared = [];
        testVendorSync($root, $service, $dumpAutoload, $prepared);
        suiteVendorMetadata($root, $service, $prepared);

        return 0;
    } catch (\RuntimeException $error) {
        fwrite(STDERR, $error->getMessage()."\n");

        return $error instanceof VendorSetupRequired ? 2 : 1;
    }
}

/** Match the regular-file permissions/timestamps that the canonical rsync -anc comparator checks.
 * Directory metadata was already excluded by vendorCheck. Links/hardlinks are refused by the shared guard.
 */
function suiteVendorMetadata(string $root, string $service, ?array $prepared = null): void
{
    $app = $root.'/apps/'.$service;
    $installed = testVendorJson($app.'/vendor/composer/installed.json');
    foreach ($installed['packages'] as $package) {
        if (($package['dist']['type'] ?? null) !== 'path') {
            continue;
        }
        $source = realpath($app.'/'.$package['dist']['url']);
        $target = $app.'/vendor/'.$package['name'];
        if ($source === false || ! (str_starts_with($source, $root.'/modules/'.$service.'/')
            || str_starts_with($source, $root.'/packages/') || str_starts_with($source, $root.'/.private/'))
            || realpath(dirname($target)) !== dirname($target)) {
            throw new \RuntimeException('invalid path-package metadata boundary');
        }
        if (is_link($target) && realpath($target) === $source) {
            continue;
        }
        if (realpath($target) !== $target) {
            throw new \RuntimeException('missing or linked vendor package');
        }
        $entries = $prepared[$package['name']]['entries']
            ?? testVendorTree($source, array_merge(['/vendor/', '/node_modules/', '/.git/'], \vendorMirrorExcludes($source)));
        foreach ($entries as $path => $hash) {
            if ($hash === 'dir') {
                continue;
            }
            $from = $source.'/'.$path;
            $to = $target.'/'.$path;
            testVendorRegular($from);
            testVendorRegular($to);
            $mode = fileperms($from) & 07777;
            $modified = filemtime($from);
            $group = filegroup($from);
            if ($mode === (fileperms($to) & 07777) && $modified === filemtime($to) && $group === filegroup($to)) {
                continue;
            }
            $contents = file_get_contents($from);
            if ($contents === false || hash('sha256', $contents) !== $hash) {
                throw new \RuntimeException('source changed during vendor metadata preparation');
            }
            testVendorWrite($to, $contents, $mode);
            if ($group !== filegroup($to) && ! chgrp($to, $group)) {
                throw new \RuntimeException('cannot normalize vendor file group');
            }
            if (! touch($to, $modified)) {
                throw new \RuntimeException('cannot normalize vendor file timestamp');
            }
        }
    }
}
