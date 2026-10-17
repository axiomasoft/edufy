<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('school');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
Http::preventStrayRequests();
$queries = [];
DB::listen(function ($query) use ($input, &$queries): void {
    $queries[] = $query->sql;
    if (preg_match('/^update "idt_school_staff"/i', $query->sql) === 1) {
        if ($input['terminal_partial'] ?? false) {
            throw new WireException(ErrorCode::Conflict);
        }
        if ($input['transient_partial'] ?? false) {
            throw new RuntimeException('Named transient fault after membership mutation.');
        }
    }
    if (($input['fail_remember'] ?? false) && str_starts_with($query->sql, 'INSERT INTO "org_wire_commands"')) {
        throw new RuntimeException('Named transient fault after outcome insertion.');
    }
});
if ($input['kill_after_commit'] ?? false) {
    app('events')->listen(TransactionCommitted::class, function ($event) use ($input): void {
        if ($event->connection->transactionLevel() === 0) {
            $row = DB::table('org_wire_commands')->where('caller_service', $input['caller'])->where('operation_id', $input['envelope']['operation_id'])->first();
            if ($row !== null) {
                file_put_contents($input['commit_evidence'], json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login,
                    'body' => json_decode($row->response_body, true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR));
                posix_kill(getmypid(), SIGKILL);
            }
        }
    });
}
if (isset($input['barrier'])) {
    touch($input['barrier'].'.'.getmypid());
    $deadline = microtime(true) + 10;
    while (! is_file($input['barrier'])) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('School process barrier timed out.');
        }
        usleep(10_000);
    }
}
if ($input['ambient'] ?? false) {
    DB::beginTransaction();
}
$request = Request::create($input['path'], 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$input['bearer']], content: json_encode($input['envelope'], JSON_THROW_ON_ERROR));
$kernel = app(Kernel::class);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);
if ($input['ambient'] ?? false) {
    DB::rollBack();
}
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login, 'pid' => getmypid(),
    'status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
    'replay' => $response->headers->get('Edufy-Idempotent-Replay'), 'queries' => $queries, 'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
