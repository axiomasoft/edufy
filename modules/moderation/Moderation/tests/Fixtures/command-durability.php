<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\Ports\Ai\AgentRunHandle;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Ports\Identity\ActorPrincipals;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\Identity\SchoolPermissionReader;
use Moderation\Application\Prescreen\PrescreenVerdictExtractor;
use Moderation\Domain\Models\Report;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('moderation');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$reads = [];
$outside = function (string $owner) use (&$reads): void {
    if (DB::transactionLevel() !== 0) {
        throw new LogicException($owner.' IO under SQL transaction.');
    }
    $reads[] = ['owner' => $owner, 'transaction_level' => DB::transactionLevel()];
};
// Real Identity HTTP; policy/Commerce/AgentRunner/crisis facts below are explicitly named fixtures.
$actualActor = app(ActorPrincipals::class);
$actor = Mockery::mock(ActorPrincipals::class);
$actor->shouldReceive('accountId')->andReturnUsing(function (string $credential) use ($actualActor, $outside): ?string {
    $outside('identity');

    return $actualActor->accountId($credential);
});
app()->instance(ActorPrincipals::class, $actor);
$authority = Mockery::mock(PlatformModerationReader::class);
$authority->shouldReceive('canReviewClubVetting')->andReturnUsing(function () use ($input, $outside): bool {
    $outside('moderator_authority_fixture');

    return $input['moderator'] ?? true;
});
app()->instance(PlatformModerationReader::class, $authority);
$schoolAuthority = Mockery::mock(SchoolPermissionReader::class);
$schoolAuthority->shouldReceive('actorIdsFor')->andReturnUsing(function () use ($outside): array {
    $outside('school_authority_fixture');

    return [];
});
app()->instance(SchoolPermissionReader::class, $schoolAuthority);
$wait = function () use ($input): void {
    if (isset($input['external_barrier'])) {
        touch($input['external_barrier'].'.ready');
        $deadline = microtime(true) + 15;
        while (! is_file($input['external_barrier'].'.release')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('External dispatch barrier timed out.');
            }
            usleep(10_000);
        }
    }
};
if (($input['provider'] ?? 'default') !== 'default') {
    $entitlement = Mockery::mock(EntitlementPort::class);
    $entitlement->shouldReceive('isAgentEnabled')->andReturnUsing(function () use ($outside): bool {
        $outside('commerce_fixture');

        return true;
    });
    app()->instance(EntitlementPort::class, $entitlement);
    $runner = Mockery::mock(AgentRunner::class);
    $runner->shouldReceive('run')->andReturnUsing(function (AgentRunRequest $request) use ($input, $outside, $wait): AgentRunHandle {
        $outside('agent_fixture');
        file_put_contents($input['effects'], "dispatch\n", FILE_APPEND | LOCK_EX);
        $wait();
        if ($input['lose_external'] ?? false) {
            posix_kill(getmypid(), SIGKILL);
        }
        $task = (string) Str::uuid7();
        app(PrescreenVerdictExtractor::class)->remember($task, ['verdict' => $input['provider'] === 'allow' ? 'allow' : 'hold']);

        return new AgentRunHandle($task, 'completed');
    });
    app()->instance(AgentRunner::class, $runner);
}
if ($input['crisis_fixture'] ?? false) {
    $reporter = Mockery::mock(CrisisReporter::class);
    $reporter->shouldReceive('report')->andReturnUsing(function () use ($input, $outside, $wait): string {
        $outside('crisis_fixture');
        file_put_contents($input['effects'], "crisis\n", FILE_APPEND | LOCK_EX);
        $wait();
        if ($input['lose_external'] ?? false) {
            posix_kill(getmypid(), SIGKILL);
        }
        if ($input['crisis_unknown'] ?? false) {
            throw new RuntimeException('Named ambiguous optional AI outcome.');
        }

        return (string) Str::uuid7();
    });
    app()->instance(CrisisReporter::class, $reporter);
}
if ($input['terminal_partial'] ?? false) {
    Report::created(function (): never {
        throw new WireException(ErrorCode::Conflict);
    });
}
if ($input['fail_remember'] ?? false) {
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'INSERT INTO "mod_wire_commands"')) {
            throw new RuntimeException('Named transient fault after local effect and outcome insertion.');
        }
    });
}
if ($input['kill_after_commit'] ?? false) {
    app('events')->listen(TransactionCommitted::class, function ($event) use ($input): void {
        if ($event->connection->transactionLevel() === 0) {
            $row = DB::table('mod_wire_commands')->where('caller_service', $input['caller'])->where('operation_id', $input['envelope']['operation_id'])->first();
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
            throw new RuntimeException('Process start barrier timed out.');
        }
        usleep(10_000);
    }
}
if ($input['ambient'] ?? false) {
    DB::beginTransaction();
}
$response = app(WireKernel::class)->handle('POST', $input['path'], ['authorization' => 'Bearer '.$input['bearer']], json_encode($input['envelope'], JSON_THROW_ON_ERROR));
if ($input['ambient'] ?? false) {
    DB::rollBack();
}
echo json_encode(['login' => DB::selectOne('SELECT session_user AS login')->login, 'pid' => getmypid(),
    'status' => $response->status, 'body' => $response->body, 'headers' => $response->headers,
    'reads' => $reads, 'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
