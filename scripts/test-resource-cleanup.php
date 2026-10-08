<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Tests\Support\TestResourceGuard;

require_once dirname(__DIR__).'/tests/Support/TestResourceGuard.php';
require dirname(__DIR__).'/vendor/autoload.php';

$id = TestResourceGuard::runId();
$root = TestResourceGuard::storageRoot();
$marker = $root.'/.edufy-test-run';

if (is_link($root) || ! is_dir($root) || realpath($root) !== $root
    || ! is_file($marker) || trim((string) file_get_contents($marker)) !== $id) {
    fwrite(STDERR, "Refusing cleanup of unowned storage {$root}.".PHP_EOL);
    exit(1);
}

if (! (new Filesystem)->deleteDirectory($root)) {
    fwrite(STDERR, "Unable to remove owned storage {$root}.".PHP_EOL);
    exit(1);
}

echo "TEST_RESOURCE_STORAGE_REMOVED {$id}".PHP_EOL;
