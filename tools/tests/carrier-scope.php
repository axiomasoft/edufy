<?php

declare(strict_types=1);

/** Technical scope witness on the clean-install database, with a real runtime LOGIN and integration functions. */
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\OutboxWriter;
use Edufy\Outbox\Relay;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
require $root.'/apps/ai/vendor/autoload.php';
$database = getenv('DB_DATABASE');
if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || $database !== 'edufy_clean_'.TestResourceGuard::runId()
    || getenv('DB_USERNAME') !== 'ai_runtime' || getenv('DB_URL') || getenv('REDIS_URL')) {
    throw new RuntimeException('Carrier scope proof requires the run-owned clean-install database and ai_runtime.');
}
// Publish the auxiliary worker notification to the run-owned jobs table.
putenv('TEST_QUEUE_MODE=database');
TestResourceGuard::configure($root.'/apps/ai');
$storage = TestResourceGuard::storageRoot();
if (file_exists($storage) || is_link($storage)) {
    throw new RuntimeException('Carrier scope run storage already exists; a fresh run id is required.');
}
foreach (['bootstrap/cache', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'app/testing'] as $directory) {
    mkdir($storage.'/'.$directory, 0o777, true);
}
file_put_contents($storage.'/.edufy-test-run', TestResourceGuard::runId());
$lock = fopen($storage.'/.edufy-test-run', 'r');
if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
    throw new RuntimeException('Cannot lock carrier scope run storage.');
}
$app = require $root.'/apps/ai/bootstrap/app.php';
// The enclosing clean-install contour has its own exact run-derived DB name, marker and runtime role.
putenv('DB_DATABASE='.$database);
$_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = $database;
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'FAIL carrier scope: '.$error->getMessage()."\n");
    exit(1);
});
TestResourceGuard::assertStorage($app);
$identity = DB::selectOne("SELECT current_user AS current_role, session_user AS session_role, r.rolcanlogin AS can_login,
    r.rolsuper AS superuser, pg_get_userbyid(d.datdba) AS database_owner,
    shobj_description(d.oid, 'pg_database') AS ownership_marker
    FROM pg_database d JOIN pg_roles r ON r.rolname = session_user WHERE d.datname = current_database()");
TestResourceGuard::assertDatabaseIdentity($identity, 'ai_runtime', (string) $identity->database_owner);

// Test-only registry and effect: this proves transport context, not a crisis/provider business outcome.
$tenant = $app->make(TenantContext::class);
$registry = new class($tenant) implements EventRegistry
{
    public array $observed = [];

    public function __construct(private readonly TenantContext $tenant) {}

    public function all(): array
    {
        return [];
    }

    public function definition(string $name, int $version): array
    {
        return ['payload_fields' => [], 'subscribers' => ['aicore.scope_fixture']];
    }

    public function validate(DomainEvent $event): array
    {
        return $event->jsonSerialize()['payload'];
    }

    public function subscriber(string $consumerKey): callable
    {
        return function (EventEnvelopeData $event): void {
            $this->observed[$event->eventId] = [$this->tenant->key()->type, $this->tenant->key()->id, $event->schoolId, $event->payload];
        };
    }
};
$app->instance(EventRegistry::class, $registry);
$writer = $app->make(OutboxWriter::class);
$relay = $app->make(Relay::class);
$school = (string) Str::uuid7();
$expected = [];
foreach ([new TenantKey('school', $school), TenantKey::platform()] as $key) {
    $event = $tenant->runFor($key, function () use ($tenant, $registry, $writer): DomainEvent {
        $event = new class($tenant, $registry, ['marker' => 'scope-fixture']) extends DomainEvent
        {
            public static function name(): string
            {
                return 'aicore.scope_fixture';
            }
        };
        DB::transaction(fn () => $writer->append($event));

        return $event;
    });
    $expected[$event->eventId] = [$key->type, $key->id, $event->schoolId, $event->jsonSerialize()['payload']];
}
$worker = new TenantKey('school', (string) Str::uuid7());
$tenant->runFor($worker, function () use ($relay, $tenant, $worker): void {
    if ($relay->publishPending() !== 2 || $relay->consumeLocal('aicore.scope_fixture') !== 2 || $tenant->key() !== $worker) {
        throw new RuntimeException('Carrier scope publication/delivery count or worker-context restoration failed.');
    }
});
ksort($registry->observed);
ksort($expected);
if ($registry->observed !== $expected) {
    throw new RuntimeException('Committed scope/payload changed between writer, integration publication and receiver.');
}
foreach (array_keys($expected) as $id) {
    if (DB::table('carrier_inbox')->where('event_id', $id)->where('consumer_key', 'aicore.scope_fixture')->count() !== 1) {
        throw new RuntimeException('Fenced receiver did not persist its inbox receipt.');
    }
}
if ($relay->consumeLocal('aicore.scope_fixture') !== 0) {
    throw new RuntimeException('Completed delivery repeated its effect.');
}
$legacy = (string) Str::uuid7();
$oldAppend = 'SELECT integration.appendevt(?::text, ?::uuid, ?::text, 1, ARRAY[?]::text[], ?::jsonb, NULL, NULL, now(), ?::text, NULL, ?::uuid) AS created';
$legacyBindings = ['aicore', $legacy, 'aicore.scope_fixture_legacy', 'aicore.scope_fixture', '{}', 'system', null];
DB::selectOne($oldAppend, $legacyBindings);
// A duplicate under a new API must not silently upgrade the provenance of an already published legacy row.
$duplicate = DB::selectOne(Relay::APPEND_SQL, ['aicore', $legacy, 'aicore.scope_fixture_legacy', 1, '{"aicore.scope_fixture"}', '{}', null, null, now(), 'system', null, null, true]);
if ($duplicate?->created !== false) {
    throw new RuntimeException('Legacy duplicate unexpectedly replaced a publication.');
}
$oldFive = (string) Str::uuid7();
DB::selectOne('SELECT integration.appendevt(?::text, ?::uuid, ?::text, 1, ARRAY[?]::text[])', ['aicore', $oldFive, 'aicore.scope_fixture_legacy', 'aicore.scope_fixture']);
if ($relay->consumeLocal('aicore.scope_fixture') !== 2 || count($registry->observed) !== 2
    || DB::table('carrier_inbox')->whereIn('event_id', [$legacy, $oldFive])->exists()) {
    throw new RuntimeException('Unproven legacy platform origin reached a handler/inbox.');
}
// The old 12-argument school form remains usable: a nonnull school is unambiguous.
$legacySchool = (string) Str::uuid7();
$legacyBindings[1] = $legacySchool;
$legacyBindings[2] = 'aicore.scope_fixture_school';
$legacyBindings[6] = $school;
DB::selectOne($oldAppend, $legacyBindings);
if ($relay->consumeLocal('aicore.scope_fixture') !== 1 || ($registry->observed[$legacySchool] ?? null) !== ['school', $school, $school, []]) {
    throw new RuntimeException('Compatible legacy school publication lost its scope.');
}
try {
    DB::selectOne(Relay::APPEND_SQL, ['aicore', (string) Str::uuid7(), 'aicore.scope_fixture', 1, '{}', '{}', null, null, now(), 'system', null, $school, true]);
    throw new RuntimeException('Inconsistent school/platform declaration was accepted.');
} catch (QueryException $error) {
    if (($error->errorInfo[0] ?? null) !== '22023') {
        throw $error;
    }
}
echo "carrier-scope: PASS 3 real deliveries, school/platform origin, payload, worker restoration, inbox, duplicates, 5/12-arg legacy quarantine, school compatibility and invalid scope rejection\n";
