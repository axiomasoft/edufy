<?php

declare(strict_types=1);

// php -S router of Edufy\Wire\Testing\DoubleServer (testing transport only; never part of a service image route).
require getenv('EDUFY_WIRE_AUTOLOAD');

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Testing\ContractDouble;
use Edufy\Wire\Testing\FileIdempotencyRegistry;

$catalog = new ContractCatalog((string) getenv('EDUFY_WIRE_CONTRACTS'));
$owner = (string) getenv('EDUFY_WIRE_OWNER');
$state = (string) getenv('EDUFY_WIRE_STATE');
$credentials = new CredentialStore($owner, [[
    'caller' => (string) getenv('EDUFY_WIRE_CALLER'), 'sha256' => (string) getenv('EDUFY_WIRE_CREDENTIAL_SHA256'),
    'operations' => array_keys($catalog->operations($owner)), 'testing' => true,
]], production: false);
$plan = json_decode((string) @file_get_contents($state.'/plan.json'), true) ?: [];
$kernel = ContractDouble::kernel($catalog, $owner, $credentials, new FileIdempotencyRegistry($state.'/idempotency'), $plan);
$headers = [];
foreach (getallheaders() as $k => $v) {
    $headers[strtolower($k)] = $v;
}
$response = $kernel->handle($_SERVER['REQUEST_METHOD'], (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $headers, (string) file_get_contents('php://input'));
http_response_code($response->status);
header('Content-Type: application/json');
foreach ($response->headers as $k => $v) {
    header("{$k}: {$v}");
}
echo $response->json();
