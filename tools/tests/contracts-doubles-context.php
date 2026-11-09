<?php

declare(strict_types=1);

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;

require dirname(__DIR__).'/bin/lib/wire-autoload.php';

$root = dirname(__DIR__, 2);
$catalog = new ContractCatalog($root.'/contracts');

// A recording proxy observes the actual CLI without replacing its client, schemas or owner handlers.
if (PHP_SAPI === 'cli-server') {
    $uri = $_SERVER['REQUEST_URI'];
    $target = parse_url($uri);
    if (($target['scheme'] ?? null) !== 'http' || ($target['host'] ?? null) !== '127.0.0.1' || ! isset($target['port'])) {
        throw new RuntimeException('The regression proxy only forwards to a loopback ContractDouble.');
    }
    $raw = (string) file_get_contents('php://input');
    $request = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    $op = null;
    foreach ($catalog->operations($request->scope->owner) as $candidate) {
        if ($candidate->path === $target['path']) {
            $op = $candidate;
            break;
        }
    }
    if ($op === null) {
        throw new RuntimeException('Unknown double operation.');
    }
    $example = $op->examples['request'];
    $started = hrtime(true);
    $response = null;
    $transportError = null;
    try {
        $response = (new Client(['proxy' => '', 'http_errors' => false, 'allow_redirects' => false]))->request(
            $_SERVER['REQUEST_METHOD'], $uri, ['headers' => getallheaders(), 'body' => $raw, 'timeout' => 3.0],
        );
    } catch (GuzzleException $error) {
        // The CLI may stop its double while the final timed-out handler is still sleeping.
        $transportError = $error::class;
    }
    $body = (string) $response?->getBody();
    $record = [
        'operation' => $op->id, 'method' => $_SERVER['REQUEST_METHOD'], 'uri' => $uri, 'started' => $started,
        'elapsed_ms' => (hrtime(true) - $started) / 1_000_000,
        'request_sha256' => hash('sha256', $raw), 'response_sha256' => hash('sha256', $body),
        'request_violations' => $catalog->validator()->validate($request, $op->requestSchemaId),
        'operation_id' => $request->operation_id, 'correlation_id' => $request->correlation_id, 'scope' => $request->scope,
        'actor_preserved' => $request->actor_credential === $example->actor_credential,
        'revision_preserved' => ($request->expected_revision ?? null) === ($example->expected_revision ?? null),
        'reason_preserved' => $request->reason === ($example->reason ?? null),
        'causation_preserved' => $request->causation_id === ($example->causation_id ?? null),
        'http_status' => $response?->getStatusCode(), 'replayed' => $response?->getHeaderLine('Edufy-Idempotent-Replay') === 'true',
        'transport_error' => $transportError, 'response' => $body === '' ? null : json_decode($body, true, 512, JSON_THROW_ON_ERROR),
    ];
    file_put_contents((string) getenv('EDUFY_CONTRACTS_CONTEXT_RECORDS'), json_encode($record, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    http_response_code($response?->getStatusCode() ?? 502);
    header('Content-Type: application/json');
    if ($response?->hasHeader('Edufy-Idempotent-Replay')) {
        header('Edufy-Idempotent-Replay: '.$response->getHeaderLine('Edufy-Idempotent-Replay'));
    }
    echo $body;

    return;
}

$dir = $argv[1] ?? sys_get_temp_dir().'/edufy-contracts-context-'.bin2hex(random_bytes(6));
if (file_exists($dir) || ! mkdir($dir, 0700, true)) {
    throw new RuntimeException('Regression evidence requires a fresh directory.');
}
$dir = realpath($dir);
$errors = [];
$expect = static function (bool $condition, string $message) use (&$errors): void {
    if (! $condition) {
        $errors[] = $message;
    }
};
$socket = stream_socket_server('tcp://127.0.0.1:0');
if ($socket === false) {
    throw new RuntimeException('Cannot reserve a loopback proxy port.');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$env = getenv();
$env['PHP_CLI_SERVER_WORKERS'] = '4';
$env['EDUFY_CONTRACTS_CONTEXT_RECORDS'] = $dir.'/transport.jsonl';
$proxy = proc_open([PHP_BINARY, '-S', $address, __FILE__], [0 => ['pipe', 'r'], 1 => ['file', $dir.'/proxy.log', 'a'], 2 => ['file', $dir.'/proxy.log', 'a']], $pipes, $root, $env);
if (! is_resource($proxy)) {
    throw new RuntimeException('Cannot start the recording proxy.');
}
try {
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $probe = @stream_socket_client('tcp://'.$address, $errno, $errstr, 0.1);
        if ($probe !== false) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(50_000);
    }
    if (! $ready) {
        throw new RuntimeException('The recording proxy did not start.');
    }
    $env['HTTP_PROXY'] = 'http://'.$address;
    $env['http_proxy'] = 'http://'.$address;
    $env['NO_PROXY'] = $env['no_proxy'] = '';
    $commands = [];
    foreach (['files', 'government'] as $owner) {
        $env['TEST_RUN_ID'] = 'context_'.bin2hex(random_bytes(6));
        $cmd = [PHP_BINARY, 'tools/bin/contracts', 'doubles', '--owner='.$owner, '--out='.$dir.'/'.$owner.'.json'];
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $dir.'/'.$owner.'.stdout.log', 'w'], 2 => ['file', $dir.'/'.$owner.'.stderr.log', 'w']], $pipes, $root, $env);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot run the canonical doubles CLI.');
        }
        fclose($pipes[0]);
        $exit = proc_close($process);
        $commands[] = ['cmd' => $cmd, 'exit' => $exit, 'run_id' => $env['TEST_RUN_ID']];
        $expect($exit === 0, $owner.': canonical doubles failed');
        $report = json_decode((string) file_get_contents($dir.'/'.$owner.'.json'), true, 512, JSON_THROW_ON_ERROR);
        $count = count($catalog->operations($owner));
        $expect(($report['owners'][$owner] ?? null) === $count && $report['errors'] === 0, $owner.': owner coverage/findings');
        $expect(($report['scenarios'] ?? null) === array_fill_keys(['success', 'reject', 'unavailable', 'timeout', 'stale', 'duplicate'], $count), $owner.': six scenario families');
    }
    // Let the final timed-out HTTP handler finish recording its actual reply before stopping the proxy.
    usleep(1_000_000);
    file_put_contents($dir.'/commands.json', json_encode($commands, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
} finally {
    $status = proc_get_status($proxy);
    if ($status['running']) {
        exec('pkill -TERM -P '.(int) $status['pid']);
        proc_terminate($proxy);
    }
    proc_close($proxy);
}

$observed = [];
foreach (file($dir.'/transport.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $observed[$record['operation']][] = $record;
}
foreach (['files', 'government'] as $owner) {
    foreach ($catalog->operations($owner) as $op) {
        $rows = $observed[$op->id] ?? [];
        usort($rows, static fn (array $a, array $b): int => $a['started'] <=> $b['started']);
        $expect(count($rows) === ($op->isCommand() ? 8 : 7), $op->id.': observed HTTP exchanges');
        if (count($rows) !== ($op->isCommand() ? 8 : 7)) {
            continue;
        }
        foreach ($rows as $row) {
            $expect($row['request_violations'] === [], $op->id.': schema-valid observed request');
            foreach (['actor', 'revision', 'reason', 'causation'] as $field) {
                $expect($row[$field.'_preserved'], $op->id.': preserved example '.$field);
            }
        }
        $expect(count(array_unique(array_column(array_slice($rows, 0, 6), 'operation_id'))) === 6, $op->id.': fresh scenario operation IDs');
        $expect(count(array_unique(array_column(array_slice($rows, 0, 6), 'correlation_id'))) === 6, $op->id.': fresh scenario correlation IDs');
        $example = $op->examples['request'];
        $expect(! in_array($example->operation_id, array_column($rows, 'operation_id'), true)
            && ! in_array($example->correlation_id, array_column($rows, 'correlation_id'), true), $op->id.': regenerated example call IDs');
        $expect($rows[0]['http_status'] === $op->successStatus, $op->id.': success over HTTP');
        $expect($rows[1]['http_status'] === 422 && ($rows[1]['response']['details'] ?? null) === [['reason' => 'double.rejected']], $op->id.': configured reject handler over HTTP');
        $expect($rows[2]['http_status'] === 503 && $rows[2]['response']['code'] === 'unavailable', $op->id.': unavailable over HTTP');
        $expect($rows[3]['http_status'] === 409 && $rows[3]['response']['code'] === 'stale_revision', $op->id.': stale over HTTP');
        $expect($rows[4]['elapsed_ms'] >= ($rows[4]['transport_error'] === null ? 800 : 350), $op->id.': timeout observed over HTTP');
        $expect($rows[5]['http_status'] === $op->successStatus && $rows[6]['http_status'] === $op->successStatus
            && $rows[5]['operation_id'] === $rows[6]['operation_id'] && $rows[6]['replayed'] === $op->isCommand()
            && $rows[5]['response']['data'] === $rows[6]['response']['data'], $op->id.': duplicate HTTP semantics');
        if ($op->isCommand()) {
            $expect($rows[7]['operation_id'] === $rows[5]['operation_id'] && $rows[7]['correlation_id'] !== $rows[5]['correlation_id']
                && $rows[7]['scope'] !== $rows[5]['scope'] && $rows[7]['http_status'] === 409
                && $rows[7]['response']['code'] === 'idempotency_conflict', $op->id.': schema-valid changed-input IdempotencyConflict over HTTP');
        }
    }
}

// Keep local preflight and malformed-response negatives distinct from the HTTP scenario proof.
$negatives = [];
foreach (['files.attachments.status', 'government.vetting.approve', 'government.vetting.approval_status'] as $id) {
    $op = $catalog->operation($id);
    $example = $op->examples['request'];
    $scope = (array) $example->scope;
    $payload = (array) $example->payload;
    $context = new CallContext(CallContext::uuid(), CallContext::uuid(), $scope, $example->actor_credential,
        $example->causation_id, $example->expected_revision ?? null, $example->reason);
    $server = (new DoubleServer($root.'/contracts', $op->owner, 'context_regression', $dir.'/negative-'.str_replace('.', '-', $id), dirname(__DIR__).'/bin/lib/wire-autoload.php'))->start();
    try {
        $history = [];
        $stack = HandlerStack::create();
        $stack->push(Middleware::history($history));
        $client = new WireClient($catalog, $server->endpoint(), http: new Client(['handler' => $stack, 'proxy' => '']));
        $invalidActor = new CallContext(CallContext::uuid(), CallContext::uuid(), $scope, null,
            $example->causation_id, $example->expected_revision ?? null, $example->reason);
        $r = $client->call($id, $payload, $invalidActor);
        $expect($r->error === ErrorCode::Invalid && $r->httpStatus === null && $history === [], $id.': missing actor rejected before HTTP');
        $r = $client->call($id, [], $context);
        $expect($r->error === ErrorCode::Invalid && $r->httpStatus === null && $history === [], $id.': malformed payload rejected before HTTP');
        if ($op->isCommand()) {
            $missingRevision = new CallContext(CallContext::uuid(), CallContext::uuid(), $scope, $example->actor_credential);
            $r = $client->call($id, $payload, $missingRevision);
            $expect($r->error === ErrorCode::Invalid && $r->httpStatus === null && $history === [], $id.': missing revision rejected before HTTP');
        }
        $negatives[$id] = ['preflight_http_observed' => count($history)];
        $server->plan([$id => ['scenario' => 'success', 'data' => ['unexpected_regression_field' => true]]]);
        $r = $client->call($id, $payload, $context);
        $expect(count($history) === 1 && $r->error === ErrorCode::Unavailable && $r->httpStatus === 503
            && $r->outcome === ($op->isCommand() ? Outcome::Unknown : Outcome::NotApplied),
            $id.': malformed owner response rejected over HTTP');
        $negatives[$id] += ['malformed_response_http_observed' => count($history), 'http_status' => $r->httpStatus, 'error' => $r->error?->value, 'outcome' => $r->outcome->value];
    } finally {
        $server->stop();
    }
}
file_put_contents($dir.'/negatives.json', json_encode($negatives, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
$report = ['errors' => $errors, 'observed_operations' => count($observed), 'observed_http_exchanges' => array_sum(array_map('count', $observed)), 'evidence' => $dir];
file_put_contents($dir.'/result.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
echo json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
exit($errors === [] ? 0 : 1);
