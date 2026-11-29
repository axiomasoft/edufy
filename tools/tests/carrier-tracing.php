<?php

declare(strict_types=1);

/** E1 trace proof. Run after db provision and db migrate school on the run-owned PostgreSQL database. */

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\OutboxWriter;
use Edufy\Outbox\Relay;
use Edufy\Runtime\Logging\CorrelationContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
require_once $root.'/apps/school/vendor/autoload.php';
require_once $root.'/tools/bin/db';

$run = getenv('TEST_RUN_ID') ?: '';
$database = 'edufy_'.$run.'_test';
if (! preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $run) || getenv('EDUFY_DB_DISPOSABLE') !== '1'
    || getenv('EDUFY_DB_DATABASE') !== $database || getenv('DB_URL') || getenv('REDIS_URL')) {
    throw new RuntimeException('Carrier tracing requires the run-owned disposable PostgreSQL database.');
}
$admin = EdufyTools\admin();
$marker = $admin->query("SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = current_database()")->fetchColumn();
if ($marker !== 'edufy-test-run:'.$run) {
    throw new RuntimeException('Carrier tracing database has no matching ownership marker.');
}
foreach (EdufyTools\artisanEnv('school', 'school_runtime') + [
    'APP_ENV' => 'testing', 'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'stderr',
] as $key => $value) {
    if (str_starts_with($key, 'DB_') || in_array($key, ['APP_ENV', 'APP_KEY', 'QUEUE_CONNECTION', 'CACHE_STORE', 'LOG_CHANNEL'], true)) {
        $_SERVER[$key] = $_ENV[$key] = $value;
        putenv("{$key}={$value}");
    }
}
$app = require $root.'/apps/school/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();
Bus::fake();

$context = $app->make(CorrelationContext::class);
$tenant = $app->make(TenantContext::class);
$registry = new class($context) implements EventRegistry
{
    public const CONSUMER = 'journal.trace_fixture';

    public array $observed = [];

    public function __construct(private readonly CorrelationContext $context) {}

    public function all(): array
    {
        return [];
    }

    public function definition(string $name, int $version): array
    {
        return ['scope' => 'platform', 'payload_fields' => [], 'subscribers' => [self::CONSUMER]];
    }

    public function validate(DomainEvent $event): array
    {
        return $event->jsonSerialize()['payload'];
    }

    public function subscriber(string $consumerKey): callable
    {
        return function (EventEnvelopeData $event): void {
            $this->observed[$event->eventId] = [$event, $this->context->snapshot(), $this->context->traceparent()];
            if ($event->payload['marker'] === 'throws') {
                throw new RuntimeException('fixture handler failed');
            }
        };
    }
};
$app->instance(EventRegistry::class, $registry);
$writer = $app->make(OutboxWriter::class);
$relay = $app->make(Relay::class);
$consumer = $registry::CONSUMER;
$check = static function (bool $passed, string $message): void {
    if (! $passed) {
        throw new RuntimeException($message);
    }
    echo "PASS {$message}\n";
};
$makeEvent = static fn (string $marker): DomainEvent => new class($tenant, $registry, ['marker' => $marker]) extends DomainEvent
{
    public static function name(): string
    {
        return 'journal.trace_fixture';
    }
};
$write = static function (OutboxWriter $writer, DomainEvent ...$events) use ($tenant): void {
    $tenant->runFor(TenantKey::platform(), fn () => DB::transaction(function () use ($writer, $events): void {
        foreach ($events as $event) {
            $writer->append($event);
        }
    }));
};

$traceId = 'aabbccddaabbccddaabbccddaabbccdd';
$parentSpanId = 'abc01234abc01234';
$context->adopt(null, "00-{$traceId}-{$parentSpanId}-00");
$producerTraceparent = $context->traceparent();
$producerSpanId = $context->spanId();
$traced = $makeEvent('traced');
$failed = $makeEvent('throws');
$write($writer, $traced, $failed);
$carrier = DB::table('carrier_outbox')->where('id', $traced->eventId)->sole();
$check($carrier->traceparent === $producerTraceparent && $context->traceId() === $traceId
    && $producerSpanId !== $parentSpanId && json_decode($carrier->payload, true, flags: JSON_THROW_ON_ERROR) === ['marker' => 'traced'],
    'writer stores the current trace separately from the unchanged business payload');

$context->clear();
$untraced = $makeEvent('null');
$write($writer, $untraced);
$malformed = $makeEvent('malformed');
$badTraceparent = '00-00000000000000000000000000000000-1111111111111111-01';
$malformedWriter = new OutboxWriter($registry, $tenant, traceparentProvider: static fn (): string => $badTraceparent);
$write($malformedWriter, $malformed);
$check(DB::table('carrier_outbox')->whereIn('id', [$untraced->eventId, $malformed->eventId])->whereNull('traceparent')->count() === 2,
    'writer accepts absent and malformed metadata as NULL');
try {
    $admin->prepare('UPDATE school.carrier_outbox SET traceparent = ? WHERE id = ?::uuid')->execute([$badTraceparent, $malformed->eventId]);
    throw new RuntimeException('carrier constraint accepted an all-zero trace ID');
} catch (PDOException $error) {
    $check(($error->errorInfo[0] ?? null) === '23514', 'carrier constraint rejects invalid direct writes');
}

$check($relay->publishPending() === 4, 'relay publishes every carrier row');
$readPublication = $admin->prepare('SELECT traceparent, payload::text FROM integration.publications WHERE event_id = ?::uuid');
foreach ([[$traced, $producerTraceparent], [$failed, $producerTraceparent], [$untraced, null], [$malformed, null]] as [$event, $expected]) {
    $readPublication->execute([$event->eventId]);
    $publication = $readPublication->fetch(PDO::FETCH_ASSOC);
    $check($publication !== false && $publication['traceparent'] === $expected
        && json_decode($publication['payload'], true, flags: JSON_THROW_ON_ERROR) === $event->jsonSerialize()['payload'],
        'publication preserves trace metadata and payload for '.$event->jsonSerialize()['payload']['marker']);
}

// Simulate a publication containing historical or corrupt metadata that bypassed the SQL append validation.
$admin->prepare('UPDATE integration.publications SET traceparent = ? WHERE event_id = ?::uuid')
    ->execute(['not-a-trace', $malformed->eventId]);
$context->adopt('0198a000-0000-7000-8000-0000000000aa', '00-cccccccccccccccccccccccccccccccc-dddddddddddddddd-01');
$previous = $context->snapshot();
$deliver = static function (DomainEvent $event) use ($relay, $consumer, $context, $previous, $check): void {
    $check($relay->consumeLocal($consumer, limit: 1) === 1, 'fenced delivery claims '.$event->jsonSerialize()['payload']['marker']);
    $check($context->snapshot() === $previous, 'worker context restored after '.$event->jsonSerialize()['payload']['marker']);
};

// Claims are ordered by availability and event ID, so make fixture order explicit.
$order = $admin->prepare("UPDATE integration.deliveries SET available_at = now() - interval '1 minute' + ?::integer * interval '1 second' WHERE event_id = ?::uuid");
$events = [$traced, $failed, $untraced, $malformed];
foreach ($events as $index => $event) {
    $order->execute([$index, $event->eventId]);
}
foreach ($events as $event) {
    $deliver($event);
}
$seenTraceIds = [];
foreach ($events as $event) {
    [$envelope, $active, $activeTraceparent] = $registry->observed[$event->eventId]
        ?? throw new RuntimeException('Handler was never called for '.$event->eventId);
    $check($envelope->traceparent === $activeTraceparent && OutboxWriter::validTraceparent($activeTraceparent) === $activeTraceparent
        && $activeTraceparent !== null && $envelope->jsonSerialize()['traceparent'] === $activeTraceparent
        && $envelope->payload === $event->jsonSerialize()['payload'], 'handler sees a valid envelope trace and unchanged payload for '.$envelope->payload['marker']);
    $seenTraceIds[] = $active['traceId'];
    if ($event === $traced || $event === $failed) {
        $check($active['traceId'] === $traceId && $active['spanId'] !== $producerSpanId && $active['traceFlags'] === '00',
            'handler keeps the producer trace and flags with a new span');
    }
}
$check(count(array_unique([$seenTraceIds[0], $seenTraceIds[2], $seenTraceIds[3], $previous['traceId']])) === 4,
    'NULL and malformed deliveries each open a fresh trace');
$check(DB::table('carrier_inbox')->whereIn('event_id', [$traced->eventId, $untraced->eventId, $malformed->eventId])->count() === 3
    && ! DB::table('carrier_inbox')->where('event_id', $failed->eventId)->exists(), 'fence commits successful receipts and rolls back the failed handler');
$state = $admin->prepare('SELECT state, attempts FROM integration.deliveries WHERE event_id = ?::uuid');
$state->execute([$failed->eventId]);
$check($state->fetch(PDO::FETCH_ASSOC) === ['state' => 'pending', 'attempts' => 1], 'throwing handler returns to pending retry');

echo "carrier-tracing: ok\n";
