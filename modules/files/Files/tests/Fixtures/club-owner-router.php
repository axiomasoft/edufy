<?php

declare(strict_types=1);

/*
 * php -S router of ClubVisibilityBridgeTest: a school owner endpoint of the REAL WireKernel for the school contract
 * (bearer, request and response schema validation) whose school.visibility.check handler records what Files sent and
 * answers like the owner would by account and purpose, from the plan file. Testing transport only.
 */

require getenv('CV_AUTOLOAD');

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Testing\FileIdempotencyRegistry;

$catalog = new ContractCatalog((string) getenv('CV_CONTRACTS'));
$state = (string) getenv('CV_STATE');
$credentials = new CredentialStore('school', [[
    'caller' => 'files', 'sha256' => (string) getenv('CV_SHA256'), 'operations' => ['school.visibility.check'], 'testing' => true,
]], production: false);
$handlers = new HandlerRegistry($catalog, 'school');
$handlers->bind('school.visibility.check', static function (OperationRequest $request) use ($state): HandlerResult {
    file_put_contents($state.'/calls.jsonl', json_encode([
        'scope' => $request->scope, 'payload' => $request->payload, 'expected_revision' => $request->expectedRevision,
    ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    $plan = json_decode((string) file_get_contents($state.'/plan.json'), true, flags: JSON_THROW_ON_ERROR);
    $answer = $plan['answers'][$request->payload['account_id']][$request->scope['purpose']] ?? $plan['default'];

    return new HandlerResult(['result' => $answer]);
}, static fn (OperationRequest $request): string => 'double:'.$request->caller->service);
$kernel = new WireKernel($catalog, 'school', $credentials, $handlers, new FileIdempotencyRegistry($state.'/idempotency'));

$headers = [];
foreach (getallheaders() as $name => $value) {
    $headers[strtolower($name)] = $value;
}
$body = (string) file_get_contents('php://input');
$plan = json_decode((string) @file_get_contents($state.'/plan.json'), true) ?: [];
if (($plan['legacy_without_revision'] ?? false) === true) {
    // An owner that predates the persisted revision: a visible answer without the integer (schema-invalid).
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['operation_id' => json_decode($body, true)['operation_id'] ?? null, 'status' => 'done', 'revision' => null, 'data' => ['result' => ['visible' => true]]]);

    return;
}
$response = $kernel->handle($_SERVER['REQUEST_METHOD'], (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $headers, $body);
http_response_code($response->status);
header('Content-Type: application/json');
foreach ($response->headers as $name => $value) {
    header("{$name}: {$value}");
}
echo $response->json();
