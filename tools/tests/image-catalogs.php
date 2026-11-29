<?php

declare(strict_types=1);

// Only the data-staging seam: no image build, release, vendor or database.
require __DIR__.'/../bin/lib/image-catalogs.php';
require __DIR__.'/../bin/lib/image-attestations.php';

use function EdufyTools\assertBuildArgsSafe;
use function EdufyTools\loadImageBuildPolicy;
use function EdufyTools\stageOwnerCatalogs;

$root = dirname(__DIR__, 2);
$temporary = sys_get_temp_dir().'/edufy-image-catalogs-'.bin2hex(random_bytes(8));
$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
try {
    $policy = loadImageBuildPolicy($root);
    $args = [
        'BASE_IMAGE' => 'example.test/edufy/base@sha256:'.str_repeat('a', 64), 'SERVICE' => 'school',
        'COMPOSER_OFFLINE' => '0', 'BOOT_PROBE' => 'strict', 'GIT_SHA' => str_repeat('b', 40),
        'LOCK_HASH' => str_repeat('c', 32), 'BASE_DIGEST' => 'sha256:'.str_repeat('a', 64),
    ];
    assertBuildArgsSafe($args, $policy);
    $expect($policy['schema_version'] === 'edufy.image-build-policy.v1'
        && array_keys($args) === $policy['secret_hygiene']['allowed_build_args'], 'build policy covers all seven internal build arguments');
    foreach (['notifications' => 'notifications/v1/categories.json', 'platform' => 'platform/v1/*.json'] as $owner => $pattern) {
        $context = $temporary.'/'.$owner;
        stageOwnerCatalogs($root, $context, $owner);
        $expected = [];
        foreach (glob($root.'/contracts/*/'.$pattern) as $file) {
            $relative = substr($file, strlen($root) + 1);
            $expected[$relative] = hash_file('sha256', $file);
        }
        $actual = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($context, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $actual[substr($file->getPathname(), strlen($context) + 1)] = hash_file('sha256', $file->getPathname());
        }
        ksort($actual);
        ksort($expected);
        $expect($actual === $expected && $actual !== [], $owner.' stages all exact catalog bytes and no foreign code or other contracts');
        stageOwnerCatalogs($root, $context, $owner);
        $expect(count(glob($context.'/contracts/*/'.$pattern)) === count($expected), $owner.' repeated staging preserves file set');
    }
    stageOwnerCatalogs($root, $temporary.'/school', 'school');
    $expect(! file_exists($temporary.'/school'), 'other images do not stage foreign catalogs');
    try {
        stageOwnerCatalogs($temporary.'/empty', $temporary.'/missing', 'notifications');
        throw new RuntimeException('Missing release data was accepted.');
    } catch (RuntimeException $exception) {
        $expect(str_contains($exception->getMessage(), 'release catalogs missing'), 'missing release catalogs fail before build');
    }
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($temporary);
}
echo 'image catalogs: '.$passed.' pass'.PHP_EOL;
