<?php

declare(strict_types=1);

use Edufy\Testing\ServiceWorker;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

require dirname(__DIR__, 2).'/vendor/autoload.php';
ServiceWorker::boot();
// File persistence is fixture-only, inside the already guarded BFF storage. APP_KEY differs from Identity.
$root = TestResourceGuard::storageRoot();
$files = $root.'/framework/student-browser-sessions';
is_dir($files) || mkdir($files, 0700, true);
config(['session.driver' => 'file', 'session.files' => $files]);
if (is_file(getenv('EDUFY_STUDENT_CLOCK_FILE') ?: '/nonexistent')) {
    Carbon::setTestNow(trim(file_get_contents(getenv('EDUFY_STUDENT_CLOCK_FILE'))));
}
$kernel = app(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
