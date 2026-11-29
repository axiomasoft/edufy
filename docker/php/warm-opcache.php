#!/usr/bin/env php
<?php

declare(strict_types=1);

$classmapPath = $argv[1] ?? '/var/www/html/vendor/composer/autoload_classmap.php';
if (! is_file($classmapPath)) {
    fwrite(STDERR, "warm-opcache: missing classmap {$classmapPath}\n");
    exit(1);
}
if (! function_exists('opcache_compile_file')) {
    fwrite(STDERR, "warm-opcache: opcache extension not active\n");
    exit(1);
}

/** @var array<string, string> $classmap */
$classmap = require $classmapPath;
$compiled = 0;
$skipped = 0;
foreach (array_unique(array_values($classmap)) as $file) {
    if (! is_file($file) || ! str_ends_with($file, '.php')) {
        continue;
    }
    if (@opcache_compile_file($file)) {
        $compiled++;
    } else {
        $skipped++;
    }
}

fwrite(STDOUT, "warm-opcache: compiled={$compiled} skipped={$skipped}\n");
if ($compiled === 0) {
    fwrite(STDERR, "warm-opcache: zero files compiled\n");
    exit(1);
}
