<?php

declare(strict_types=1);

use Edufy\Testing\ServiceWorker;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/apps/community/vendor/autoload.php';
try {
    ServiceWorker::boot();
} catch (Throwable $error) {
    error_log('Native boot failure: '.$error::class.': '.$error->getMessage());
    throw $error;
}
if (getenv('APP_ENV') !== 'testing' || getenv('EDUFY_TEST_OWNER_RUNTIME') !== 'community_runtime'
    || DB::selectOne('SELECT session_user AS login')->login !== 'community_runtime') {
    throw new RuntimeException('Native transcript HTTP requires this run owning Community runtime.');
}
config(['community.wire.credentials' => json_decode(getenv('EDUFY_TEST_WIRE_CREDENTIALS'), true, flags: JSON_THROW_ON_ERROR)]);
$kernel = app(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
