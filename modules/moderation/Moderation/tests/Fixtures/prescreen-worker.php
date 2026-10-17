<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\Ports\Ai\AgentRunHandle;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Prescreen\PrescreenVerdictExtractor;

require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
ServiceWorker::boot();
config()->set('database.connections.pgsql.username', getenv('EDUFY_TEST_OWNER_RUNTIME'));
config()->set('database.connections.pgsql.password', getenv('EDUFY_TEST_OWNER_PASSWORD'));
DB::purge('pgsql');
$login = DB::selectOne('SELECT session_user AS login')->login;
if ($login !== 'moderation_runtime') {
    throw new RuntimeException('Prescreen worker requires an actual moderation_runtime LOGIN.');
}
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$entitlement = Mockery::mock(EntitlementPort::class);
$entitlement->shouldReceive('isAgentEnabled')->andReturnUsing(function () use ($input): bool {
    if (DB::transactionLevel() !== 0) {
        throw new RuntimeException('Commerce observation under SQL transaction.');
    }
    if ($input['mode'] === 'wait') {
        touch($input['prefix'].'.ready');
        $deadline = microtime(true) + 10;
        while (! is_file($input['prefix'].'.release')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Prescreen Commerce barrier timed out.');
            }
            usleep(10_000);
        }
    }

    return true;
});
app()->instance(EntitlementPort::class, $entitlement);
$runner = Mockery::mock(AgentRunner::class);
$runner->shouldReceive('run')->andReturnUsing(function (AgentRunRequest $request) use ($input): AgentRunHandle {
    if (DB::transactionLevel() !== 0) {
        throw new RuntimeException('Agent dispatch under SQL transaction.');
    }
    file_put_contents($input['prefix'].'.effects', "dispatch\n", FILE_APPEND | LOCK_EX);
    if ($input['mode'] === 'lost') {
        exit(0); // Simulated process loss after remote mutation, before receiving its handle.
    }
    $id = (string) Str::uuid7();
    app(PrescreenVerdictExtractor::class)->remember($id, ['verdict' => 'allow']);

    return new AgentRunHandle($id, 'completed');
});
app()->instance(AgentRunner::class, $runner);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['request']['school_id']), function () use ($input, $login): array {
    try {
        return ['result' => 'accepted', 'login' => $login, 'view' => app(PrescreenDecisions::class)->request('community', $input['request'])];
    } catch (CapabilityUnavailable) {
        return ['result' => 'unavailable', 'login' => $login];
    } catch (BoundaryRejected $error) {
        return ['result' => $error->reason, 'login' => $login];
    }
});
echo json_encode($result, JSON_THROW_ON_ERROR);
