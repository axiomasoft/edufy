<?php

declare(strict_types=1);

/**
 * Per-consumer delivery fence on a disposable database from tools/tests/delivery-fence.sh.
 * Mutations stay on edufy_<TEST_RUN_ID>_test (TestResourceGuard::databaseName).
 */

use Edufy\Outbox\DeferredIntent;
use Edufy\Outbox\FencedConsumer;
use Edufy\Outbox\InboxRetention;
use Edufy\Outbox\IntentWorker;
use Edufy\Outbox\Relay;
use Edufy\Testing\TestResourceGuard;

$root = dirname(__DIR__, 2);
$autoload = $root.'/apps/notifications/vendor/autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "delivery-fence: missing {$autoload}\n");
    exit(2);
}
require $autoload;

$database = getenv('EDUFY_DB_DATABASE') ?: '';
$run = getenv('TEST_RUN_ID') ?: '';
try {
    $guardRun = TestResourceGuard::runId();
    $guardDatabase = TestResourceGuard::databaseName();
} catch (Throwable $error) {
    fwrite(STDERR, 'delivery-fence: '.$error->getMessage()."\n");
    exit(2);
}
if ($run !== $guardRun || $database !== $guardDatabase || ! str_contains($database, $guardRun)) {
    fwrite(STDERR, "delivery-fence: database must be {$guardDatabase}\n");
    exit(2);
}
if ((getenv('EDUFY_DB_DISPOSABLE') ?: '') !== '1') {
    fwrite(STDERR, "delivery-fence: EDUFY_DB_DISPOSABLE=1 is required\n");
    exit(2);
}
if (! FencedConsumer::retentionCoversReplay()) {
    fwrite(STDERR, "delivery-fence: inbox retention is shorter than the replay window\n");
    exit(2);
}

$host = getenv('EDUFY_DB_HOST') ?: '';
$port = getenv('EDUFY_DB_PORT') ?: '5432';
$pass = static function (string $role): string {
    $value = getenv('EDUFY_DB_PASSWORD_'.strtoupper($role));
    if (! is_string($value) || $value === '') {
        fwrite(STDERR, "delivery-fence: missing password for {$role}\n");
        exit(2);
    }

    return $value;
};
$pdo = static function (string $user, string $password, ?string $schema = null) use ($host, $port, $database): PDO {
    $connection = new PDO("pgsql:host={$host};port={$port};dbname={$database}", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $connection->exec('SET search_path TO '.($schema ?? explode('_', $user, 2)[0]));

    return $connection;
};
$failed = 0;
$passed = 0;
$check = static function (bool $ok, string $name) use (&$failed, &$passed): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
    if ($ok) {
        $passed++;
    } else {
        $failed++;
    }
};
$sqlState = static function (Throwable $error): string {
    return $error instanceof PDOException ? (string) ($error->errorInfo[0] ?? '') : '';
};

$admin = $pdo(getenv('EDUFY_DB_ADMIN_USER') ?: '', getenv('EDUFY_DB_ADMIN_PASSWORD') ?: '', 'integration');
$school = $pdo('school_runtime', $pass('school_runtime'));
$notifications = $pdo('notifications_runtime', $pass('notifications_runtime'));
$files = $pdo('files_runtime', $pass('files_runtime'));
$seq = 0;
$uuid = static function () use (&$seq): string {
    $seq++;

    return sprintf('33333333-3333-7333-8333-%012d', $seq);
};
$bind = static function (PDO $connection, string $sql, array $args = []): array {
    $statement = $connection->prepare($sql);
    $statement->execute($args);
    $rows = $statement->fetchAll(PDO::FETCH_OBJ);

    return $rows === false ? [] : $rows;
};
$tools = static function (PDO $connection) use ($bind): array {
    $query = static function (string $sql, array $args = []) use ($connection, $bind): array {
        return $bind($connection, $sql, $args);
    };
    $transaction = static function (callable $callback) use ($connection): mixed {
        $connection->beginTransaction();
        try {
            $result = $callback();
            $connection->commit();

            return $result;
        } catch (Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $error;
        }
    };

    return [
        new FencedConsumer($query, $transaction),
        new IntentWorker($query, $transaction),
        new InboxRetention($query),
        $query,
    ];
};
[$notifyConsumer, $notifyIntents, $notifyRetention] = $tools($notifications);
[$filesConsumer] = $tools($files);
$known = static fn (string $name, int $version): bool => $version === 1 && $name === 'journal.mark.published';
$effect = static function (PDO $connection, string $table, string $key) use ($uuid): Closure {
    return static function (object $row) use ($connection, $table, $key, $uuid): mixed {
        $connection->prepare("INSERT INTO {$table} (id, event_id, consumer_key) VALUES (?::uuid, ?::uuid, ?)")
            ->execute([$uuid(), $row->event_id, $key]);

        return null;
    };
};
$countOf = static function (PDO $connection, string $sql, array $args = []) use ($bind): int {
    return (int) ($bind($connection, $sql, $args)[0]->n ?? 0);
};
$publish = static function (PDO $connection, string $event, array $recipients, string $payload, ?string $aggregate = null, ?int $revision = null, int $version = 1, string $name = 'journal.mark.published') use ($bind): void {
    $literal = '{'.implode(',', array_map(static fn (string $key): string => '"'.$key.'"', $recipients)).'}';
    $bind($connection, Relay::APPEND_SQL, [
        'journal', $event, $name, $version, $literal, $payload, $aggregate, $revision,
        '2026-10-10T00:00:00Z', 'system', null, null, true,
    ]);
};
$ready = static function (PDO $admin, string $event, string $key): void {
    $admin->prepare("UPDATE integration.deliveries SET available_at = clock_timestamp() + interval '1 day' WHERE consumer_key = ? AND event_id <> ?::uuid AND state = 'pending'")
        ->execute([$key, $event]);
    $admin->prepare("UPDATE integration.deliveries SET available_at = clock_timestamp() WHERE event_id = ?::uuid AND consumer_key = ? AND state IN ('pending', 'leased')")
        ->execute([$event, $key]);
};

$admin->exec('CREATE TABLE notifications.delivery_fixture_effect (id uuid PRIMARY KEY, event_id uuid NOT NULL, consumer_key text NOT NULL)');
$admin->exec('CREATE TABLE files.delivery_fixture_effect (id uuid PRIMARY KEY, event_id uuid NOT NULL, consumer_key text NOT NULL)');
$admin->exec('GRANT SELECT, INSERT ON notifications.delivery_fixture_effect TO notifications_runtime');
$admin->exec('GRANT SELECT, INSERT ON files.delivery_fixture_effect TO files_runtime');
$notifications->exec("SELECT integration.regconsumer('notify.route_event')");
$files->exec("SELECT integration.regconsumer('files.delivery_fixture')");

$pair = $uuid();
$publish($school, $pair, ['notify.route_event', 'files.delivery_fixture'], '{"n":1}', 'agg-pair', 1);
$notifyCalls = 0;
$notifyOutcome = $notifyConsumer->consume('notify.route_event', $known, static function () use (&$notifyCalls): never {
    $notifyCalls++;
    throw new RuntimeException('notify failed');
});
$fileOutcome = $filesConsumer->consume('files.delivery_fixture', $known, $effect($files, 'delivery_fixture_effect', 'files.delivery_fixture'));
$notifyState = $bind($admin, "SELECT state, attempts FROM integration.deliveries WHERE event_id = ?::uuid AND consumer_key = 'notify.route_event'", [$pair])[0];
$fileState = $bind($admin, "SELECT state, attempts FROM integration.deliveries WHERE event_id = ?::uuid AND consumer_key = 'files.delivery_fixture'", [$pair])[0];
$delivered = $bind($admin, 'SELECT delivered_at IS NULL AS open FROM integration.publications WHERE event_id = ?::uuid', [$pair])[0];
$check($notifyOutcome === 'retry' && $fileOutcome === 'applied', 'two consumers: one retry does not block the other apply');
$check($notifyState->state === 'pending' && (int) $notifyState->attempts === 1 && $fileState->state === 'completed' && (int) $fileState->attempts === 1, 'retry state stays on the failed consumer');
$check($delivered->open === true || $delivered->open === 't' || $delivered->open === '1', 'global delivered waits for every pinned recipient');
$check($countOf($notifications, 'SELECT count(*) AS n FROM carrier_inbox WHERE event_id = ?::uuid', [$pair]) === 0, 'failed consumer rolled the inbox back');
$check($countOf($files, 'SELECT count(*) AS n FROM delivery_fixture_effect WHERE event_id = ?::uuid', [$pair]) === 1, 'successful consumer kept one local row');
$ready($admin, $pair, 'notify.route_event');
$notifyConsumer->consume('notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$both = $bind($admin, 'SELECT delivered_at IS NOT NULL AS done FROM integration.publications WHERE event_id = ?::uuid', [$pair])[0];
$check(($both->done === true || $both->done === 't' || $both->done === '1') && $countOf($notifications, 'SELECT count(*) AS n FROM delivery_fixture_effect WHERE event_id = ?::uuid', [$pair]) === 1, 'global delivered after both recipients, still one notify row');

$crash = $uuid();
$publish($school, $crash, ['notify.route_event'], '{"n":2}', 'agg-crash', 1);
$before = $notifyConsumer->consume('notify.route_event', $known, static function (object $row) use ($notifications, $uuid): never {
    $notifications->prepare('INSERT INTO delivery_fixture_effect (id, event_id, consumer_key) VALUES (?::uuid, ?::uuid, ?)')->execute([$uuid(), $row->event_id, 'notify.route_event']);
    throw new RuntimeException('kill before commit');
});
$check($before === 'retry' && $countOf($notifications, 'SELECT count(*) AS n FROM delivery_fixture_effect WHERE event_id = ?::uuid', [$crash]) === 0 && $countOf($notifications, 'SELECT count(*) AS n FROM carrier_inbox WHERE event_id = ?::uuid', [$crash]) === 0, 'kill before commit rolls back effect and inbox');
$backoff = $bind($admin, "SELECT available_at > clock_timestamp() AS later, state FROM integration.deliveries WHERE event_id = ?::uuid AND consumer_key = 'notify.route_event'", [$crash])[0];
$check(($backoff->later === true || $backoff->later === 't' || $backoff->later === '1') && $backoff->state === 'pending', 'retry is a separate step with available_at');
$ready($admin, $crash, 'notify.route_event');
$after = $notifyConsumer->consume('notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$again = $notifyConsumer->consume('notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$check($after === 'applied' && $again === 'empty' && $countOf($notifications, 'SELECT count(*) AS n FROM delivery_fixture_effect WHERE event_id = ?::uuid', [$crash]) === 1, 'kill after commit then replay keeps one mutation');

$staleEvent = $uuid();
$publish($school, $staleEvent, ['notify.route_event'], '{"n":3}', 'agg-stale', 1);
$ready($admin, $staleEvent, 'notify.route_event');
$claimed = $bind($notifications, "SELECT event_id::text AS event_id, lease_token::text AS lease_token FROM integration.claimdelivery('notify.route_event')");
$first = ($claimed[0]->event_id ?? '') === $staleEvent ? $claimed[0]->lease_token : null;
$admin->prepare("UPDATE integration.deliveries SET lease_expires_at = clock_timestamp() - interval '1 second' WHERE event_id = ?::uuid AND consumer_key = 'notify.route_event'")->execute([$staleEvent]);
$secondClaim = $bind($notifications, "SELECT event_id::text AS event_id, lease_token::text AS lease_token FROM integration.claimdelivery('notify.route_event')");
$second = ($secondClaim[0]->event_id ?? '') === $staleEvent ? $secondClaim[0]->lease_token : '';
$staleApply = $notifyConsumer->apply($staleEvent, (string) $first, 'notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$freshApply = $notifyConsumer->apply($staleEvent, (string) $second, 'notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$check($first !== null && $first !== $second && $staleApply === 'fence' && $freshApply === 'applied' && $countOf($notifications, 'SELECT count(*) AS n FROM delivery_fixture_effect WHERE event_id = ?::uuid', [$staleEvent]) === 1, 'expired lease rejects the stale worker and applies once');

$held = $uuid();
$publish($school, $held, ['files.delivery_fixture'], '{"n":4}', 'agg-held', 1);
$ready($admin, $held, 'files.delivery_fixture');
$heldClaim = $bind($files, "SELECT event_id::text AS event_id, lease_token::text AS lease_token FROM integration.claimdelivery('files.delivery_fixture')");
$holder = $pdo('files_runtime', $pass('files_runtime'));
$other = $pdo('files_runtime', $pass('files_runtime'));
$holder->beginTransaction();
$bind($holder, "SELECT event_id::text AS event_id FROM integration.lockdelivery(?::uuid, 'files.delivery_fixture', ?::uuid)", [$held, $heldClaim[0]->lease_token ?? '']);
$blocked = false;
$blockState = '';
try {
    $other->exec("SET lock_timeout = '300ms'");
    $bind($other, "SELECT lease_token::text AS lease_token FROM integration.reclaimdelivery(?::uuid, 'files.delivery_fixture')", [$held]);
} catch (PDOException $error) {
    $blocked = true;
    $blockState = $sqlState($error);
}
$holder->prepare('INSERT INTO delivery_fixture_effect (id, event_id, consumer_key) VALUES (?::uuid, ?::uuid, ?)')->execute([$uuid(), $held, 'files.delivery_fixture']);
$bind($holder, "SELECT integration.ackdelivery(?::uuid, 'files.delivery_fixture', ?::uuid, 'applied')", [$held, $heldClaim[0]->lease_token]);
$holder->commit();
$reclaim = $bind($other, "SELECT lease_token::text AS lease_token FROM integration.reclaimdelivery(?::uuid, 'files.delivery_fixture')", [$held]);
$check($blocked && $blockState === '55P03' && $reclaim === [] && $countOf($files, 'SELECT count(*) AS n FROM delivery_fixture_effect WHERE event_id = ?::uuid', [$held]) === 1, 'reclaim blocks on the effect lock and does not apply twice');

$orderHigh = $uuid();
$orderLow = $uuid();
$orderOld = $uuid();
$publish($school, $orderHigh, ['notify.route_event'], '{"n":5}', 'agg-order', 2);
$publish($school, $orderLow, ['notify.route_event'], '{"n":6}', 'agg-order', 1);
$ready($admin, $orderHigh, 'notify.route_event');
$gap = $notifyConsumer->consume('notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$gapRow = $bind($admin, "SELECT state, disposition, attempts, out_of_order_deferrals FROM integration.deliveries WHERE event_id = ?::uuid AND consumer_key = 'notify.route_event'", [$orderHigh])[0];
$ready($admin, $orderLow, 'notify.route_event');
$low = $notifyConsumer->consume('notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$ready($admin, $orderHigh, 'notify.route_event');
$high = $notifyConsumer->consume('notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$publish($school, $orderOld, ['notify.route_event'], '{"n":7}', 'agg-order', 1);
$old = $notifyConsumer->consume('notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$orderCount = $countOf($notifications, 'SELECT count(*) AS n FROM delivery_fixture_effect WHERE event_id IN (?::uuid, ?::uuid, ?::uuid)', [$orderHigh, $orderLow, $orderOld]);
$check($gap === 'gap' && $gapRow->state === 'pending' && $gapRow->disposition === 'out_of_order' && (int) $gapRow->attempts === 0 && (int) $gapRow->out_of_order_deferrals === 1 && $low === 'applied' && $high === 'applied' && $old === 'stale' && $orderCount === 2, 'out-of-order and stale revisions get an explicit disposition and one mutation each');

$unknown = $uuid();
$publish($school, $unknown, ['notify.route_event'], '{"kept":true}', 'agg-unknown', 1, 99);
$unknownOutcome = $notifyConsumer->consume('notify.route_event', $known, $effect($notifications, 'delivery_fixture_effect', 'notify.route_event'));
$unknownRow = $bind($admin, "SELECT d.state, d.last_error, p.payload::text AS payload FROM integration.deliveries d JOIN integration.publications p ON p.event_id = d.event_id WHERE d.event_id = ?::uuid AND d.consumer_key = 'notify.route_event'", [$unknown])[0];
$replayed = $bind($notifications, "SELECT integration.replaydelivery(?::uuid, 'notify.route_event') AS ok", [$unknown])[0];
$afterReplay = $bind($admin, 'SELECT d.state, p.payload::text AS payload FROM integration.deliveries d JOIN integration.publications p ON p.event_id = d.event_id WHERE d.event_id = ?::uuid', [$unknown])[0];
$admin->prepare("UPDATE integration.deliveries SET available_at = clock_timestamp() + interval '1 day' WHERE event_id = ?::uuid")->execute([$unknown]);
$check($unknownOutcome === 'quarantine' && $unknownRow->state === 'dead' && $unknownRow->last_error === 'unknown-version' && str_contains((string) $unknownRow->payload, 'kept') && ($replayed->ok === true || $replayed->ok === 't' || $replayed->ok === '1') && $afterReplay->state === 'pending' && str_contains((string) $afterReplay->payload, 'kept'), 'unknown version keeps the payload and can be replayed');

$dead = $uuid();
$publish($school, $dead, ['files.delivery_fixture'], '{"n":8}', 'agg-dead', 1);
$failures = 0;
for ($attempt = 0; $attempt < 12; $attempt++) {
    $ready($admin, $dead, 'files.delivery_fixture');
    $outcome = $filesConsumer->consume('files.delivery_fixture', $known, static function () use (&$failures): never {
        $failures++;
        throw new RuntimeException('again');
    });
    if ($outcome !== 'retry') {
        break;
    }
}
$deadRow = $bind($admin, "SELECT state, attempts, last_error FROM integration.deliveries WHERE event_id = ?::uuid AND consumer_key = 'files.delivery_fixture'", [$dead])[0];
$deadPayload = $bind($admin, 'SELECT payload::text AS payload FROM integration.publications WHERE event_id = ?::uuid', [$dead])[0];
$bind($files, "SELECT integration.replaydelivery(?::uuid, 'files.delivery_fixture')", [$dead]);
$restored = $filesConsumer->consume('files.delivery_fixture', $known, $effect($files, 'delivery_fixture_effect', 'files.delivery_fixture'));
$check($failures === 12 && $deadRow->state === 'dead' && (int) $deadRow->attempts === 12 && str_contains((string) $deadPayload->payload, '8') && $restored === 'applied' && $countOf($files, 'SELECT count(*) AS n FROM delivery_fixture_effect WHERE event_id = ?::uuid', [$dead]) === 1, '12 failures reach a recoverable dead letter and replay applies once');

$intentEvent = $uuid();
$external = 0;
$publish($school, $intentEvent, ['notify.route_event'], '{"n":9}', 'agg-intent', 1);
$ready($admin, $intentEvent, 'notify.route_event');
$deferred = $notifyConsumer->consume('notify.route_event', $known, static function (): DeferredIntent {
    return new DeferredIntent('external', 'intent-1');
});
$intentRow = $bind($notifications, 'SELECT state FROM carrier_intents WHERE event_id = ?::uuid', [$intentEvent])[0] ?? null;
$stillOpen = $bind($admin, 'SELECT delivered_at IS NULL AS open FROM integration.publications WHERE event_id = ?::uuid', [$intentEvent])[0];
$check($deferred === 'deferred' && $external === 0 && $intentRow !== null && $intentRow->state === 'pending' && ($stillOpen->open === true || $stillOpen->open === 't' || $stillOpen->open === '1'), 'local intent is saved before the external call, and one recipient is not global delivered');
$ready($admin, $intentEvent, 'files.delivery_fixture');
$filesConsumer->consume('files.delivery_fixture', $known, static fn (): null => null);
$intentDelivered = $bind($admin, 'SELECT delivered_at IS NOT NULL AS done FROM integration.publications WHERE event_id = ?::uuid', [$intentEvent])[0];
$intentStill = $bind($notifications, 'SELECT state FROM carrier_intents WHERE event_id = ?::uuid', [$intentEvent])[0];
$check($external === 0 && $intentStill->state === 'pending' && ($intentDelivered->done === true || $intentDelivered->done === 't' || $intentDelivered->done === '1'), 'global delivered does not wait for the external call');
$ran = $notifyIntents->run(static function () use (&$external): void {
    $external++;
});
$confirmed = $bind($notifications, 'SELECT state, claim_token, submitting_lease_until, attempt_count FROM carrier_intents WHERE event_id = ?::uuid', [$intentEvent])[0];
$check($confirmed->state === 'confirmed' && $confirmed->claim_token === null && $confirmed->submitting_lease_until === null && (int) $confirmed->attempt_count === 1, 'confirmed intent clears its claim after one attempt');
$secondRun = $notifyIntents->run(static function () use (&$external): void {
    $external++;
});
$replayIntent = $notifyConsumer->consume('notify.route_event', $known, static function (): DeferredIntent {
    return new DeferredIntent('external', 'intent-2');
});
$intentCount = $countOf($notifications, 'SELECT count(*) AS n FROM carrier_intents WHERE event_id = ?::uuid', [$intentEvent]);
$check($ran === 1 && $external === 1 && $secondRun === 0 && $replayIntent === 'empty' && $intentCount === 1, 'external work runs once outside the lock and replay does not repeat it');

$denied = false;
$deniedState = '';
try {
    $bind($school, "SELECT event_id::text AS event_id FROM integration.lockdelivery(?::uuid, 'notify.route_event', ?::uuid)", [$pair, $uuid()]);
} catch (PDOException $error) {
    $denied = true;
    $deniedState = $sqlState($error);
}
$payloadDenied = false;
$payloadState = '';
try {
    $bind($school, 'SELECT payload::text AS payload FROM integration.publications WHERE event_id = ?::uuid', [$pair]);
} catch (PDOException $error) {
    $payloadDenied = true;
    $payloadState = $sqlState($error);
}
$check($denied && $deniedState === '42501' && $payloadDenied && $payloadState === '42501', 'unassigned runtime cannot lock or read the payload');

$firstPublish = $uuid();
$publish($school, $firstPublish, ['notify.route_event'], '{"body":"first"}', null, null, 1, 'journal.mark.repeated');
$publish($school, $firstPublish, ['notify.route_event', 'files.delivery_fixture'], '{"body":"second"}', null, null, 1, 'journal.mark.repeated');
$stored = $bind($admin, 'SELECT payload::text AS payload, (SELECT count(*) FROM integration.deliveries d WHERE d.event_id = p.event_id) AS n FROM integration.publications p WHERE event_id = ?::uuid', [$firstPublish])[0];
$check(str_contains((string) $stored->payload, 'first') && ! str_contains((string) $stored->payload, 'second') && (int) $stored->n === 1, 'a repeated append keeps the first payload and delivery');

$bind($notifications, "INSERT INTO carrier_inbox (id, event_id, consumer_key, processed_at, created_at) VALUES (gen_random_uuid(), ?::uuid, 'retention.fresh', clock_timestamp() - interval '1 day', clock_timestamp())", [$uuid()]);
$oldInbox = $uuid();
$bind($notifications, "INSERT INTO carrier_inbox (id, event_id, consumer_key, processed_at, created_at) VALUES (gen_random_uuid(), ?::uuid, 'retention.old', clock_timestamp() - interval '15 days', clock_timestamp())", [$oldInbox]);
$removed = $notifyRetention->purge();
$freshLeft = $countOf($notifications, "SELECT count(*) AS n FROM carrier_inbox WHERE consumer_key = 'retention.fresh'");
$oldLeft = $countOf($notifications, "SELECT count(*) AS n FROM carrier_inbox WHERE consumer_key = 'retention.old'");
$check($removed === 1 && $freshLeft === 1 && $oldLeft === 0, 'inbox retention covers the replay window and then deletes');

echo "delivery-fence: {$passed} passed, {$failed} failed\n";
exit($failed === 0 && $passed > 0 ? 0 : 1);
