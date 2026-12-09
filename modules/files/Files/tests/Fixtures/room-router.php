<?php

declare(strict_types=1);

use Edufy\Testing\ServiceWorker;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require dirname(__DIR__, 5).'/apps/files/vendor/autoload.php';
$app = ServiceWorker::boot();
require __DIR__.'/room-redis.php';
$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
