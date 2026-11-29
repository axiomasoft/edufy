#!/usr/bin/env php
<?php

declare(strict_types=1);

const SCHEMA_VERSION = "v1\n";
const REQUIRED_DIRS = [
    'app',
    'app/private',
    'app/public',
    'framework',
    'framework/cache',
    'framework/cache/data',
    'framework/sessions',
    'framework/testing',
    'framework/views',
    'logs',
];

$root = rtrim($argv[1] ?? '/var/www/html/storage', '/');
$uid = isset($argv[2]) ? (int) $argv[2] : 33;
$gid = isset($argv[3]) ? (int) $argv[3] : 33;
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

function setStoragePermissions(string $path, int $uid, int $gid, int $mode): void
{
    if ((fileowner($path) !== $uid && ! @chown($path, $uid))
        || (filegroup($path) !== $gid && ! @chgrp($path, $gid))
        || ! @chmod($path, $mode)) {
        throw new RuntimeException("cannot set permissions on {$path}");
    }
}

try {
    if (is_link($root)) {
        throw new RuntimeException("refusing symlink at {$root}");
    }
    if (! is_dir($root)) {
        throw new RuntimeException("storage root missing: {$root}");
    }

    $lockPath = $root.'/.edufy-storage-init.lock';
    $lockEntry = @lstat($lockPath);
    if ($lockEntry !== false && ($lockEntry['mode'] & 0170000) !== 0100000) {
        throw new RuntimeException("invalid lock file: {$lockPath}");
    }
    $lockHandle = @fopen($lockPath, 'c+');
    if ($lockHandle === false) {
        throw new RuntimeException("cannot acquire lock {$lockPath}");
    }

    try {
        if (! flock($lockHandle, LOCK_EX)) {
            throw new RuntimeException("cannot acquire lock {$lockPath}");
        }

        // Check that the path still names the locked file after waiting for flock.
        $lockStat = fstat($lockHandle);
        clearstatcache(true, $lockPath);
        $lockEntry = @lstat($lockPath);
        if ($lockStat === false || ($lockStat['mode'] & 0170000) !== 0100000 || $lockStat['nlink'] !== 1
            || $lockEntry === false || ($lockEntry['mode'] & 0170000) !== 0100000
            || $lockStat['dev'] !== $lockEntry['dev'] || $lockStat['ino'] !== $lockEntry['ino']) {
            throw new RuntimeException("invalid lock file: {$lockPath}");
        }

        foreach (REQUIRED_DIRS as $relative) {
            $dir = $root.'/'.$relative;
            if (is_link($dir)) {
                throw new RuntimeException("refusing symlink at {$dir}");
            }
            if (! is_dir($dir) && ! @mkdir($dir, 0775)) {
                throw new RuntimeException("mkdir failed for {$dir}");
            }
            if ($isRoot) {
                setStoragePermissions($dir, $uid, $gid, 0775);
            }
        }

        if ($isRoot) {
            setStoragePermissions($root, $uid, $gid, 0775);
        }

        $marker = $root.'/.edufy-storage-schema-version';
        if (is_link($marker) || (file_exists($marker) && ! is_file($marker))) {
            throw new RuntimeException("invalid marker file: {$marker}");
        }
        if (! is_file($marker) || @file_get_contents($marker) !== SCHEMA_VERSION) {
            $temporary = $marker.'.tmp.'.getmypid();
            // A previous container may have exited mid-write with the same PID.
            if (is_file($temporary) && ! is_link($temporary)) {
                @unlink($temporary);
            }
            $markerFile = @fopen($temporary, 'xb');
            if ($markerFile === false) {
                throw new RuntimeException("cannot create marker file: {$temporary}");
            }
            try {
                $written = @fwrite($markerFile, SCHEMA_VERSION);
                if (! fclose($markerFile) || $written !== strlen(SCHEMA_VERSION)) {
                    throw new RuntimeException('cannot write marker');
                }
                if ($isRoot) {
                    setStoragePermissions($temporary, $uid, $gid, 0644);
                }
                if (! @rename($temporary, $marker)) {
                    throw new RuntimeException('atomic marker rename failed');
                }
            } finally {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        }
    } finally {
        fclose($lockHandle);
    }
} catch (RuntimeException $error) {
    fwrite(STDERR, 'init-storage: '.$error->getMessage()."\n");
    exit(1);
}

fwrite(STDOUT, "init-storage: ok ({$root}, ".trim(SCHEMA_VERSION).")\n");
