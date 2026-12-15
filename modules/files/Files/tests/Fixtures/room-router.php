<?php

declare(strict_types=1);

use Edufy\Testing\ServiceWorker;
use Illuminate\Http\Request;

require dirname(__DIR__, 5).'/apps/files/vendor/autoload.php';
$app = ServiceWorker::boot();
require __DIR__.'/room-redis.php';
// The hub and Sheets owner callbacks run centrally before a room is selected.
config(['cache.default' => 'central']);
$app->handleRequest(Request::capture());
