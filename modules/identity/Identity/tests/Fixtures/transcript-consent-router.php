<?php

declare(strict_types=1);

use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$request = Request::capture();
$kernel = app(Kernel::class);
$response = $kernel->handle($request);
// Refs and status only; never retain actor/service credentials or browser data.
file_put_contents(TestResourceGuard::storageRoot().'/transcript-consent-http.jsonl', json_encode([
    'path' => $request->getPathInfo(), 'scope' => $request->input('scope'), 'payload' => $request->input('payload'),
    'status' => $response->getStatusCode(), 'login' => DB::selectOne('SELECT session_user AS login')->login,
], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
$response->send();
$kernel->terminate($request, $response);
