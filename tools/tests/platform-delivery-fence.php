<?php

declare(strict_types=1);

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Outbox\Relay;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
require $root.'/apps/platform/vendor/autoload.php';
foreach (['DB_CONNECTION' => 'pgsql', 'DB_SCHEMA' => 'platform', 'DB_DATABASE' => TestResourceGuard::databaseName(),
    'DB_USERNAME' => 'platform_runtime', 'DB_PASSWORD' => getenv('EDUFY_DB_PASSWORD_PLATFORM_RUNTIME'),
    'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='] as $key => $value) {
    putenv($key.'='.$value);
    $_SERVER[$key] = $_ENV[$key] = $value;
}
$app = require $root.'/apps/platform/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Let an uncaught exception fail this standalone CLI probe, including its child process.
restore_exception_handler();
config()->set('database.connections.pgsql.search_path', 'platform');
DB::purge('pgsql');
$pdo = DB::connection()->getPdo();
$marker = $pdo->query("SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = current_database()")->fetchColumn();
if (getenv('APP_ENV') !== 'testing' || $marker !== 'edufy-test-run:'.TestResourceGuard::runId()) {
    throw new RuntimeException('Platform fence requires a marked test database.');
}
$key = 'platform.fix_fence';
$pdo->prepare('SELECT integration.regconsumer(?)')->execute([$key]);
if (($argv[1] ?? '') === 'reclaim') {
    usleep(450000);
    $row = DB::select('SELECT * FROM integration.claimdelivery(?)', [$key]);
    echo json_encode(['pid' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, 'claimed' => count($row)]).PHP_EOL;
    exit(0);
}
$admin = new PDO('pgsql:host='.getenv('EDUFY_DB_HOST').';port=5432;dbname='.TestResourceGuard::databaseName(),
    getenv('EDUFY_DB_ADMIN_USER'), getenv('EDUFY_DB_ADMIN_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$registry = new class implements EventRegistry
{
    public ?Closure $duringEffect = null;

    public bool $fail = false;

    public function all(): array
    {
        return [];
    }

    public function definition(string $name, int $version): array
    {
        return ['subscribers' => ['platform.fix_fence']];
    }

    public function validate(DomainEvent $event): array
    {
        return [];
    }

    public function subscriber(string $consumerKey): callable
    {
        return function (EventEnvelopeData $event): void {
            DB::insert("INSERT INTO carrier_intents(id, event_id, consumer_key, kind, state, idempotency_key, created_at) VALUES(gen_random_uuid(), ?::uuid, 'platform.fix_fence', 'test', 'pending', ?, now())", [$event->eventId, $event->eventId]);
            if ($this->duringEffect !== null) {
                ($this->duringEffect)();
            }
            if ($this->fail) {
                throw new RuntimeException('effect-rollback');
            }
        };
    }
};
$app->instance(EventRegistry::class, $registry);
$relay = $app->make(Relay::class);
$failed = 0;
$passed = 0;
$check = function (bool $ok, string $name) use (&$failed, &$passed): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$name.PHP_EOL;
    $ok ? $passed++ : $failed++;
};
$create = function () use ($pdo, $key): array {
    $id = (string) Str::uuid7();
    $local = (string) Str::uuid7();
    $pdo->prepare("INSERT INTO domain_event_outbox(id,name,schema_version,owner_module,actor_type,payload,occurred_at,status,attempts,next_attempt_at,created_at,updated_at,claimed_at,claimed_by) VALUES(?::uuid,'platform.fix_fence',1,'platform','system','{}',now(),'delivering',0,now(),now(),now(),now()-interval '1000 seconds',?::uuid)")->execute([$id, $local]);
    $pdo->prepare("SELECT integration.appendevt('platform',?::uuid,'platform.fix_fence',1,ARRAY[?]::text[],'{}'::jsonb,NULL,NULL,now(),'system',NULL,NULL,true)")->execute([$id, $key]);

    return [$id, $local];
};
$state = function (string $id) use ($admin): string {
    $q = $admin->prepare('SELECT state FROM integration.deliveries WHERE event_id=?::uuid');
    $q->execute([$id]);

    return (string) $q->fetchColumn();
};
$effects = function (string $id) use ($pdo): int {
    $q = $pdo->prepare('SELECT count(*) FROM carrier_intents WHERE event_id=?::uuid');
    $q->execute([$id]);

    return (int) $q->fetchColumn();
};
$inbox = function (string $id) use ($pdo): int {
    $q = $pdo->prepare('SELECT count(*) FROM carrier_inbox WHERE event_id=?::uuid');
    $q->execute([$id]);

    return (int) $q->fetchColumn();
};
$claim = function (string $id) use ($pdo, $key): string {
    $q = $pdo->prepare('SELECT event_id::text, lease_token::text FROM integration.claimdelivery(?)');
    $q->execute([$key]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (! $row || $row['event_id'] !== $id) {
        throw new RuntimeException('Unexpected claimed event');
    }

    return $row['lease_token'];
};
[$id, $local] = $create();
$relay->deliver($id, $local, $key);
$check($effects($id) === 0 && $inbox($id) === 0 && $state($id) === 'pending', 'old local claim has no effect without an integration lease');
$token = $claim($id);
$relay->deliver($id, $token, $key);
$check($effects($id) === 1 && $inbox($id) === 1 && $state($id) === 'completed', 'real Platform relay commits effect/inbox/completion atomically');
$relay->deliver($id, $token, $key);
$check($effects($id) === 1, 'duplicate delivery does not repeat the effect');
[$id] = $create();
$registry->fail = true;
$old = $claim($id);
$relay->deliver($id, $old, $key);
$check($effects($id) === 0 && $inbox($id) === 0 && $state($id) === 'pending', 'handler rollback leaves one integration retry owner');
$counters = $admin->prepare('SELECT attempts, out_of_order_deferrals FROM integration.deliveries WHERE event_id = ?::uuid AND consumer_key = ?');
$counters->execute([$id, $key]);
$retry = $counters->fetch(PDO::FETCH_OBJ);
$check((int) $retry->attempts === 1 && (int) $retry->out_of_order_deferrals === 0, 'handler rollback consumes one attempt and zero deferrals');
$registry->fail = false;
$admin->prepare("UPDATE integration.deliveries SET available_at=clock_timestamp()-interval '1 second' WHERE event_id=?::uuid")->execute([$id]);
$current = $claim($id);
$releaseState = null;
try {
    $pdo->prepare('SELECT integration.releasedelivery(?::uuid, ?, ?::uuid)')->execute([$id, $key, $old]);
} catch (PDOException $error) {
    $releaseState = $error->getCode();
}
$pdo->prepare('SELECT integration.retrydelivery(?::uuid, ?, ?::uuid)')->execute([$id, $key, $old]);
$counters->execute([$id, $key]);
$leased = $counters->fetch(PDO::FETCH_OBJ);
$check($releaseState === '40001' && $state($id) === 'leased' && (int) $leased->attempts === 2 && (int) $leased->out_of_order_deferrals === 0, 'stale release and retry preserve the new lease and counters');
$relay->deliver($id, $current, $key);
$check($effects($id) === 1 && $state($id) === 'completed', 'integration retry applies the rolled-back effect once');
[$id] = $create();
$old = $claim($id);
$admin->prepare("UPDATE integration.deliveries SET lease_expires_at=clock_timestamp()-interval '1 second' WHERE event_id=?::uuid")->execute([$id]);
$relay->deliver($id, $old, $key);
$check($effects($id) === 0 && $inbox($id) === 0, 'expired lease cannot write effect/inbox');
$new = $claim($id);
$relay->deliver($id, $old, $key);
$check($effects($id) === 0, 'reclaimed lease fences the stale token');
$relay->deliver($id, $new, $key);
$check($effects($id) === 1 && $state($id) === 'completed', 'current reclaimed token succeeds');
[$id] = $create();
$token = $claim($id);
$admin->prepare("UPDATE integration.deliveries SET lease_expires_at=clock_timestamp()+interval '300 milliseconds' WHERE event_id=?::uuid")->execute([$id]);
$parentPid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
$peer = null;
$registry->duringEffect = function () use (&$peer): void {
    $p = proc_open([PHP_BINARY, __FILE__, 'reclaim'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    if (proc_close($p) !== 0) {
        throw new RuntimeException($err);
    }
    $peer = json_decode(trim($out), true, flags: JSON_THROW_ON_ERROR);
};
$relay->deliver($id, $token, $key);
$check(is_array($peer) && $peer['pid'] !== $parentPid && $peer['claimed'] === 0, 'different process cannot reclaim while the Platform effect lock is held');
$check($effects($id) === 0 && $inbox($id) === 0, 'expired completion rolls back the held effect');
$registry->duringEffect = null;
$admin->prepare("UPDATE integration.deliveries SET available_at=clock_timestamp()-interval '1 second' WHERE event_id=?::uuid")->execute([$id]);
$relay->deliver($id, $claim($id), $key);
$check($effects($id) === 1 && $state($id) === 'completed', 'recovery after held-effect rollback applies once');
echo "platform-fence: {$passed} passed, {$failed} failed; pids {$parentPid}/".($peer['pid'] ?? 'none').PHP_EOL;
exit($failed === 0 ? 0 : 1);
