<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

require_once __DIR__.'/../bootstrap/runtime.php';
$runtime = edufy_runtime_preflight(dirname(__DIR__));
if ($runtime['process'] !== 'http') {
    throw new RuntimeException('The HTTP entrypoint requires APP_PROCESS=http.');
}
// Maintenance is handled by Laravel's owner-local JSON/file middleware.
// An executable pre-rendered maintenance.php cannot precede runtime validation.

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
