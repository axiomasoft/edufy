<?php

declare(strict_types=1);

// C1.1: bootstrap of a school concurrency worker under tools/bin/test (replaces the removed root tests/bootstrap.php):
// the app under test (EDUFY_TEST_APP), the run storage and the guarded run database of the parent test. The school
// module test namespaces are autoloaded from their sources, as the module harness does.

use Edufy\Testing\ServiceWorker;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
require $appRoot.'/vendor/autoload.php';
$app = ServiceWorker::boot(array_combine(
    array_map(static fn (string $module): string => $module.'\\Tests\\', ['SchoolOrg', 'Contingent', 'Journal', 'Timetable', 'Analytics']),
    array_map(static fn (string $module): string => dirname(__DIR__, 3).'/'.$module.'/tests', ['SchoolOrg', 'Contingent', 'Journal', 'Timetable', 'Analytics']),
));

return $app;
