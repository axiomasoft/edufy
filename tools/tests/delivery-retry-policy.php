<?php

declare(strict_types=1);

use Edufy\Outbox\FencedConsumer;
use Edufy\Testing\TestResourceGuard;

use function EdufyTools\admin;
use function EdufyTools\login;

require __DIR__.'/../bin/db';
require __DIR__.'/../../packages/testing/src/TestResourceGuard.php';
require __DIR__.'/../../packages/outbox/src/FencedConsumer.php';

function check(bool $ok, string $label): void
{
    if (! $ok) {
        throw new RuntimeException($label);
    }
    echo "PASS {$label}\n";
}

function query(PDO $db, string $sql, array $args = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($args);

    return $statement;
}

function expectSqlState(string $state, callable $action): void
{
    try {
        $action();
    } catch (PDOException $error) {
        if ($error->getCode() !== $state) {
            throw $error;
        }

        return;
    }
    throw new RuntimeException("Expected SQLSTATE {$state}");
}

$database = TestResourceGuard::databaseName();
if (getenv('EDUFY_DB_DATABASE') !== $database || getenv('EDUFY_DB_DISPOSABLE') !== '1') {
    throw new RuntimeException("Expected disposable database {$database}");
}
$admin = admin();
$marker = $admin->query("SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = current_database()")->fetchColumn();
check($marker === 'edufy-test-run:'.TestResourceGuard::runId(), 'database has this run’s marker');
check(intdiv((int) $admin->query('SHOW server_version_num')->fetchColumn(), 10000) === 16, 'PostgreSQL 16');
check(FencedConsumer::MAX_ATTEMPTS === 12 && FencedConsumer::retentionCoversReplay(), '12 attempts fit within inbox retention');

$school = login('school_runtime');
$notifications = login('notifications_runtime');
$notifications->exec('SET search_path TO notifications');
$fixture = 'retry_policy_'.bin2hex(random_bytes(8));
$key = 'notify.'.$fixture;
$name = 'journal.'.$fixture;
query($notifications, 'SELECT integration.regconsumer(?)', [$key]);
$publish = static function (int $revision = 1) use ($school, $name, $key): string {
    $id = $school->query('SELECT gen_random_uuid()')->fetchColumn();
    query($school, <<<'SQL'
        SELECT integration.appendevt('journal', ?::uuid, ?, 1, ARRAY[?]::text[], '{}'::jsonb,
            ?, ?, clock_timestamp(), 'system', NULL, NULL, true)
        SQL, [$id, $name, $key, $name, $revision]);

    return $id;
};
$row = static fn (string $id): object => query($admin, <<<'SQL'
    SELECT state, disposition, attempts, out_of_order_deferrals, lease_token, lease_expires_at,
        EXTRACT(EPOCH FROM available_at - clock_timestamp()) AS delay,
        EXTRACT(EPOCH FROM available_at) AS available_epoch
    FROM integration.deliveries WHERE event_id = ?::uuid AND consumer_key = ?
    SQL, [$id, $key])->fetchObject();
$ready = static fn (string $id) => query($admin,
    'UPDATE integration.deliveries SET available_at = clock_timestamp() WHERE event_id = ?::uuid AND consumer_key = ?', [$id, $key]);
$claim = static function (string $id) use ($notifications, $key): string {
    $claim = query($notifications, 'SELECT * FROM integration.claimdelivery(?)', [$key])->fetchObject();
    if ($claim === false || $claim->event_id !== $id) {
        throw new RuntimeException("Expected to claim {$id}");
    }

    return $claim->lease_token;
};
$consumer = new FencedConsumer(
    static fn (string $sql, array $args): array => query($notifications, $sql, $args)->fetchAll(PDO::FETCH_OBJ),
    static function (callable $apply) use ($notifications): string {
        $notifications->beginTransaction();
        try {
            $result = $apply();
            $notifications->commit();

            return $result;
        } catch (Throwable $error) {
            $notifications->rollBack();
            throw $error;
        }
    },
);
$applied = [];
$consume = static function () use ($consumer, $key, $name, &$applied): string {
    return $consumer->consume($key, static fn (string $event, int $version): bool => $event === $name && $version === 1,
        static function (object $event) use (&$applied): void {
            $applied[] = $event->event_id;
        });
};

$high = $publish(2);
$column = $admin->query(<<<'SQL'
    SELECT data_type, is_nullable, column_default FROM information_schema.columns
    WHERE table_schema = 'integration' AND table_name = 'deliveries' AND column_name = 'out_of_order_deferrals'
    SQL)->fetchObject();
check($column && $column->data_type === 'integer' && $column->is_nullable === 'NO' && $column->column_default === '0',
    'out_of_order_deferrals is integer NOT NULL DEFAULT 0');
foreach (['attempts', 'out_of_order_deferrals'] as $counter) {
    expectSqlState('23514', static fn () => query($admin,
        "UPDATE integration.deliveries SET {$counter} = -1 WHERE event_id = ?::uuid AND consumer_key = ?", [$high, $key]));
    check((int) $row($high)->$counter === 0, "negative {$counter} rejected with 23514");
}

for ($i = 1; $i <= 50; $i++) {
    $ready($high);
    $outcome = $consume();
    $gap = $row($high);
    $base = min(30, 2 ** min($i - 1, 5));
    check($outcome === 'gap' && $gap->state === 'pending' && $gap->disposition === 'out_of_order'
        && (int) $gap->attempts === 0 && (int) $gap->out_of_order_deferrals === $i
        && $gap->lease_token === null && $gap->lease_expires_at === null
        && $gap->delay >= $base / 2 - 0.25 && $gap->delay <= $base,
        "deferral {$i}, attempts=0, delay={$gap->delay}s, B={$base}s");
}
$low = $publish(1);
check($consume() === 'applied' && $row($low)->state === 'completed', 'revision 1 completed');
$ready($high);
check($consume() === 'applied' && $row($high)->state === 'completed' && $applied === [$low, $high],
    'revision 2 completed after 50 gaps, both handlers ran once in order');

$id = $publish();
$token = $claim($id);
$release = static fn (string $lease) => query($notifications, 'SELECT integration.releasedelivery(?::uuid, ?, ?::uuid)', [$id, $key, $lease]);
$unchanged = static function () use ($row, $id, $token): bool {
    $leased = $row($id);

    return $leased->state === 'leased' && $leased->lease_token === $token
        && (int) $leased->attempts === 1 && (int) $leased->out_of_order_deferrals === 0;
};
expectSqlState('40001', static fn () => $release($admin->query('SELECT gen_random_uuid()')->fetchColumn()));
check($unchanged(), 'foreign token returns 40001 and preserves counters');
query($admin, "UPDATE integration.deliveries SET lease_expires_at = clock_timestamp() WHERE event_id = ?::uuid AND consumer_key = ?", [$id, $key]);
expectSqlState('40001', static fn () => $release($token));
check($unchanged(), 'expired token returns 40001 and preserves counters');
$release($claim($id));
$ready($id);
query($notifications, 'SELECT integration.quarantine(?::uuid, ?, ?::uuid)', [$id, $key, $claim($id)]);
$dead = $row($id);
check($dead->state === 'dead' && (int) $dead->attempts === 2 && (int) $dead->out_of_order_deferrals === 1,
    'quarantine retains both nonzero counters');
query($notifications, 'SELECT integration.replaydelivery(?::uuid, ?)', [$id, $key]);
$replayed = $row($id);
check($replayed->state === 'pending' && (int) $replayed->attempts === 0 && (int) $replayed->out_of_order_deferrals === 0,
    'replay resets both counters');

$retry = static function (string $id) use ($notifications, $key, $claim): object {
    // Bound the instant of scheduling using PostgreSQL's clock on this same statement.
    return query($notifications, <<<'SQL'
        WITH retried AS MATERIALIZED (SELECT integration.retrydelivery(?::uuid, ?, ?::uuid))
        SELECT EXTRACT(EPOCH FROM statement_timestamp()) AS started, EXTRACT(EPOCH FROM clock_timestamp()) AS finished
        FROM retried
        SQL, [$id, $key, $claim($id)])->fetchObject();
};
for ($attempt = 1; $attempt <= 12; $attempt++) {
    $ready($id);
    $window = $retry($id);
    $result = $row($id);
    check((int) $result->attempts === $attempt && (int) $result->out_of_order_deferrals === 0, "retry {$attempt} counters");
    if ($attempt < 12) {
        $base = min(3600, 5 * 2 ** min($attempt - 1, 10));
        check($result->state === 'pending' && $result->available_epoch >= $window->started + $base / 2
            && $result->available_epoch <= $window->finished + $base, "retry {$attempt} Equal Jitter, B={$base}s");
    } else {
        check($result->state === 'dead' && $result->disposition === 'exhausted', 'dead exhausted on attempt 12');
    }
}

$id = $publish();
$lower = [];
$upper = [];
for ($i = 0; $i < 12; $i++) {
    query($admin, 'UPDATE integration.deliveries SET attempts = 4, available_at = clock_timestamp() WHERE event_id = ?::uuid AND consumer_key = ?', [$id, $key]);
    $window = $retry($id);
    $result = $row($id);
    $lower[] = $result->available_epoch - $window->finished;
    $upper[] = $result->available_epoch - $window->started;
    check((int) $result->attempts === 5 && $result->state === 'pending'
        && $result->available_epoch >= $window->started + 40 && $result->available_epoch <= $window->finished + 80,
        'attempt 5 delay within [40, 80]s');
}
check(max($lower) > min($upper), '12 samples have distinct delays even accounting for statement duration');

foreach ([12, 2147483647] as $exhausted) {
    foreach (['claim', 'reclaim'] as $operation) {
        if ($operation === 'reclaim') {
            $claim($id);
        }
        query($admin, 'UPDATE integration.deliveries SET attempts = ?, available_at = clock_timestamp(), lease_expires_at = clock_timestamp()
            WHERE event_id = ?::uuid AND consumer_key = ?', [$exhausted, $id, $key]);
        $claimed = $operation === 'claim'
            ? query($notifications, 'SELECT * FROM integration.claimdelivery(?)', [$key])
            : query($notifications, 'SELECT * FROM integration.reclaimdelivery(?::uuid, ?)', [$id, $key]);
        $result = $row($id);
        check($claimed->fetch() === false && $result->state === 'dead' && $result->disposition === 'exhausted'
            && (int) $result->attempts === $exhausted, "{$operation} at {$exhausted} exhausts without overflow");
        query($notifications, 'SELECT integration.replaydelivery(?::uuid, ?)', [$id, $key]);
    }
}
