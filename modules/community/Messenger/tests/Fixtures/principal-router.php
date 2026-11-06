<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceWorker;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Messenger\Infrastructure\Chatom\PrincipalActorProvider;

require dirname(__DIR__, 5).'/apps/community/vendor/autoload.php';
try {
    ServiceWorker::boot();
} catch (Throwable $error) {
    error_log('Community principal boot: '.$error::class.': '.$error->getMessage());
    throw $error;
}
if (! app()->environment('testing') || getenv('EDUFY_TEST_OWNER_RUNTIME') !== 'community_runtime'
    || DB::selectOne('SELECT session_user AS login')->login !== 'community_runtime') {
    throw new RuntimeException('Community principal ingress requires its guarded owning runtime.');
}
app()->register(MessengerChatomServiceProvider::class);
app(ExceptionHandler::class)->reportable(static function (Throwable $error): void {
    error_log('Community principal fixture: '.$error::class.': '.$error->getMessage());
});
// Test-only transport for the installed request guard and actor adapter; package routes stay disabled.
Route::get('/__fixture/principal', function (Request $request) {
    $actor = app(PrincipalActorProvider::class)->fromRequest($request);
    abort_if($actor === null, 401);

    return response()->json(['account' => $actor->getChatomId(), 'login' => DB::selectOne('SELECT session_user AS login')->login]);
})->middleware('auth:principal');
$kernel = app(Kernel::class);
$request = Request::capture();
try {
    $response = $kernel->handle($request);
} catch (CapabilityUnavailable) {
    $response = response()->json(['status' => 'unavailable'], 503);
}
$response->send();
$kernel->terminate($request, $response);
