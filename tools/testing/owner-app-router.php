<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/OwnerApplications.php';
$service = getenv('EDUFY_TEST_SERVICE');
if (! is_string($service) || preg_match('/^[a-z][a-z0-9_]*$/D', $service) !== 1) {
    throw new RuntimeException('Explicit fixture owner required.');
}
OwnerApplications::boot($service);
$kernel = app(Kernel::class);
$request = Request::capture();
try {
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);
} finally {
    foreach (app('db')->getConnections() as $connection) {
        $connection->disconnect();
    }
}
