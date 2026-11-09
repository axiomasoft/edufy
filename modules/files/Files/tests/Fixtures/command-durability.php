<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Server\WireKernel;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\ReleaseHold;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\FileData;
use Files\Contracts\ReleaseHold as ReleaseHoldContract;
use Files\Infrastructure\Clients\HttpCanonicalActor;
use Files\Infrastructure\Registry\FilesLocalVisibility;
use Files\Tests\Support\CommandArchivePolicy;
use Files\Tests\Support\CommandPermission;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('files');
require dirname(__DIR__).'/Support/CommandPermission.php';
require dirname(__DIR__).'/Support/CommandArchivePolicy.php';
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
app(AttachableRegistry::class)->register('att_files', new FilesLocalVisibility,
    new CommandArchivePolicy($input['path'] !== '/internal/v1/archive-attachments/release-expired'));
if (isset($input['clock'])) {
    Carbon\Carbon::setTestNow($input['clock']);
    CarbonImmutable::setTestNow($input['clock']);
}
$permission = new CommandPermission($input['school'], $input['allow'] ?? true, $input['revision'] ?? 1);
app()->instance(ObjectPermission::class, $permission);
$actor = new class(app(HttpCanonicalActor::class)) implements CanonicalActor
{
    public array $reads = [];

    public function __construct(private HttpCanonicalActor $actual) {}

    public function accountId(?string $credential): ?string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Real Identity HTTP entered a command transaction.');
        }
        $this->reads[] = ['transaction_level' => DB::transactionLevel()];

        return $this->actual->accountId($credential);
    }
};
app()->instance(CanonicalActor::class, $actor);
if ($input['fail_release'] ?? false) {
    app()->bind(ReleaseHoldContract::class, fn () => new class(app(ReleaseHold::class)) implements ReleaseHoldContract
    {
        public function __construct(private ReleaseHold $actual) {}

        public function release(string $fileId): FileData
        {
            $this->actual->release($fileId);
            throw new LogicException('Named terminal fault after the local release effect.');
        }
    });
}
if ($input['fail_remember'] ?? false) {
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'INSERT INTO "att_wire_commands"')) {
            throw new RuntimeException('Named transient fault after local effect and outcome INSERT, before commit.');
        }
    });
}
if ($input['kill_after_commit'] ?? false) {
    app('events')->listen(TransactionCommitted::class, function ($event) use ($input): void {
        if ($event->connection->transactionLevel() === 0) {
            $row = DB::table('att_wire_commands')->where('caller_service', $input['caller'])->where('operation_id', $input['envelope']['operation_id'])->first();
            if ($row !== null) {
                // Evidence IO occurs after the real commit, before handle() can return its response.
                file_put_contents($input['commit_evidence'], json_encode(['pid' => getmypid(), 'login' => DB::selectOne('SELECT session_user AS login')->login,
                    'http_status' => $row->http_status, 'body' => json_decode($row->response_body, true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR));
                posix_kill(getmypid(), SIGKILL);
                throw new RuntimeException('SIGKILL fixture failed.');
            }
        }
    });
}
if (isset($input['barrier'])) {
    file_put_contents($input['barrier'].'.'.getmypid(), 'ready');
    $deadline = microtime(true) + 10;
    while (! is_file($input['barrier']) && microtime(true) < $deadline) {
        usleep(10_000);
    }
    if (! is_file($input['barrier'])) {
        throw new RuntimeException('Two-process barrier timed out.');
    }
}
$response = app(WireKernel::class)->handle('POST', $input['path'], ['authorization' => 'Bearer '.$input['bearer']], json_encode($input['envelope'], JSON_THROW_ON_ERROR));
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login, 'pid' => getmypid(), 'status' => $response->status,
    'body' => $response->body, 'headers' => $response->headers, 'permission_reads' => $permission->reads, 'identity_reads' => $actor->reads,
    'clock' => now('UTC')->toIso8601String(), 'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
