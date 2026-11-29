<?php

declare(strict_types=1);

use Edufy\Outbox\IntentWorker;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = dirname(__DIR__, 2);
require $root.'/apps/notifications/vendor/autoload.php';
require_once $root.'/packages/outbox/src/IntentWorker.php';

function check(bool $condition, string $label): void
{
    if (! $condition) {
        throw new RuntimeException($label);
    }
    echo "PASS {$label}\n";
}

$database = TestResourceGuard::databaseName();
if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || getenv('EDUFY_DB_DATABASE') !== $database) {
    throw new RuntimeException("Set EDUFY_DB_DISPOSABLE=1 and EDUFY_DB_DATABASE={$database} for this test run.");
}

$schema = 'intent_recovery_'.bin2hex(random_bytes(8));
$connect = static function () use ($database, $schema): PostgresConnection {
    $host = getenv('EDUFY_DB_HOST') ?: 'pgsql';
    $port = getenv('EDUFY_DB_PORT') ?: '5432';
    $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$database}",
        getenv('EDUFY_DB_ADMIN_USER') ?: 'edufy_baseline',
        getenv('EDUFY_DB_ADMIN_PASSWORD') ?: 'disposable-baseline-only',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET search_path TO {$schema}");
    $pdo->exec("SET lock_timeout = '2s'");

    return new PostgresConnection($pdo, $database, '', ['search_path' => $schema]);
};
$db = $connect();
$peer = $connect();
$worker = new IntentWorker($db->select(...), $db->transaction(...));
$other = new IntentWorker($peer->select(...), $peer->transaction(...));
$db->statement("CREATE SCHEMA {$schema}");
try {
    DB::swap($db);
    Schema::swap($db->getSchemaBuilder());
    $dir = $root.'/packages/outbox/database/migrations';
    (require $dir.'/2026_10_10_100000_create_transport_carriers.php')->up();
    (require $dir.'/2026_10_10_100200_delivery_fence_carriers.php')->up();
    $insert = static fn (string $key, string $state = 'pending'): string => $db->scalar(<<<'SQL'
        INSERT INTO carrier_intents (id, event_id, consumer_key, kind, idempotency_key, state)
        VALUES (gen_random_uuid(), gen_random_uuid(), 'test.consumer', 'external', ?, ?)
        RETURNING id
        SQL, [$key, $state]);
    $legacy = $insert('legacy', 'submitting');
    $migration = require $dir.'/2026_11_30_000200_add_intent_claim_leases.php';
    $originalColumns = Schema::getColumnListing('carrier_intents');
    $migration->up();
    $migration->down();
    check(Schema::getColumnListing('carrier_intents') === $originalColumns, 'down restores the original columns');
    $migration->up();

    $partialIndexes = $db->select(<<<'SQL'
        SELECT indexrelid::regclass::text AS name, pg_get_expr(indpred, indrelid) AS predicate
        FROM pg_index WHERE indrelid = 'carrier_intents'::regclass AND indpred IS NOT NULL
        ORDER BY name
        SQL);
    check(array_column($partialIndexes, 'name') === ['carrier_intents_pending_idx', 'carrier_intents_submitting_lease_idx']
        && str_contains($partialIndexes[0]->predicate, "'pending'")
        && str_contains($partialIndexes[1]->predicate, "'submitting'"), 'up restores both state-specific indexes');
    try {
        $db->update('UPDATE carrier_intents SET attempt_count = -1 WHERE id = ?', [$legacy]);
        throw new RuntimeException('negative attempts accepted');
    } catch (PDOException $error) {
        check($error->getCode() === '23514' && str_contains($error->getMessage(), 'carrier_intents_attempt_count_chk'),
            'negative attempts violate the named constraint');
    }

    $get = static fn (string $id): object => $peer->selectOne('SELECT * FROM carrier_intents WHERE id = ?', [$id]);
    $cleared = static function (string $id, string $state, int $attempts) use ($get): bool {
        $row = $get($id);

        return $row->state === $state && (int) $row->attempt_count === $attempts
            && $row->claim_token === null && $row->submitting_lease_until === null;
    };
    $calls = [];
    $record = static function (object $row) use (&$calls): void {
        $calls[] = $row->id;
    };
    check($worker->run($record) === 0 && $calls === [] && $cleared($legacy, 'uncertain', 0),
        'run recovers a pre-migration submitting row without an external call');

    $insert('first');
    $insert('second');
    $insert('third');
    // Historical created_at can tie, so use the same tie-breaker as the queue.
    $ordered = array_column($db->select("SELECT id FROM carrier_intents WHERE state = 'pending' ORDER BY created_at, id"), 'id');
    check(IntentWorker::DEFAULT_LIMIT === 1 && IntentWorker::DEFAULT_LEASE_SECONDS === 60
        && $worker->run($record) === 1 && $calls === [$ordered[0]] && $cleared($ordered[0], 'confirmed', 1)
        && $cleared($ordered[1], 'pending', 0) && $cleared($ordered[2], 'pending', 0),
        'default claim confirms one row and leaves two pending');
    check($worker->run($record, 2) === 2 && $cleared($ordered[1], 'confirmed', 1) && $cleared($ordered[2], 'confirmed', 1),
        'explicit claim limit processes both remaining rows');

    $expired = $insert('crash', 'submitting');
    $db->update(<<<'SQL'
        UPDATE carrier_intents SET claim_token = gen_random_uuid(), attempt_count = 1,
            submitting_lease_until = clock_timestamp() - interval '5 seconds' WHERE id = ?
        SQL, [$expired]);
    $calls = [];
    check($worker->recoverExpired() === 1 && $cleared($expired, 'uncertain', 1)
        && $worker->run($record) === 0 && $calls === [], 'expired claim goes to reconciliation without resubmission');

    $expire = static fn (object $row): int => $peer->update(<<<'SQL'
        UPDATE carrier_intents SET submitting_lease_until = clock_timestamp() - interval '1 second'
        WHERE id = ? AND claim_token = ? AND state = 'submitting'
        SQL, [$row->id, $row->claim_token]);
    $stale = $insert('stale');
    $recovered = 0;
    $done = $worker->run(static function (object $row) use ($expire, $other, &$recovered): void {
        $expire($row);
        $recovered = $other->recoverExpired();
    });
    check($recovered === 1 && $done === 0 && $cleared($stale, 'uncertain', 1),
        'completion after peer recovery counts zero and preserves uncertain');

    $late = $insert('late');
    check($worker->run($expire) === 0 && $get($late)->state === 'submitting'
        && $worker->recoverExpired() === 1 && $cleared($late, 'uncertain', 1),
        'expiry alone fences confirmation before recovery');

    $error = $insert('exception');
    check($worker->run(static function (): never {
        throw new RuntimeException('external response lost');
    }) === 0 && $cleared($error, 'uncertain', 1), 'callback failure clears the matching claim');

    foreach ([false, true] as $throws) {
        $id = $insert('replaced-token-'.(int) $throws);
        $replacement = null;
        $done = $worker->run(static function (object $row) use ($peer, $throws, &$replacement): void {
            $replacement = $peer->scalar('UPDATE carrier_intents SET claim_token = gen_random_uuid() WHERE id = ? RETURNING claim_token', [$row->id]);
            if ($throws) {
                throw new RuntimeException('external response lost');
            }
        });
        $row = $get($id);
        check($done === 0 && $replacement !== null && $row->state === 'submitting'
            && $row->claim_token === $replacement && $row->submitting_lease_until !== null,
            'replacement token fences stale '.($throws ? 'exception' : 'success'));
    }

    $insert('concurrent-a');
    $insert('concurrent-b');
    [$head, $next] = array_column($db->select("SELECT id FROM carrier_intents WHERE state = 'pending' ORDER BY created_at, id"), 'id');
    $calls = [];
    $peerDone = null;
    $done = $worker->run(static function (object $row) use ($record, $other, &$peerDone): void {
        $record($row);
        $peerDone = $other->run($record);
    });
    check($done === 1 && $peerDone === 1 && $calls === [$head, $next]
        && $cleared($head, 'confirmed', 1) && $cleared($next, 'confirmed', 1),
        'concurrent workers finish distinct rows while the first claim is live');

    $insert('locked');
    $insert('unlocked');
    $db->beginTransaction();
    try {
        $locked = $db->scalar("SELECT id FROM carrier_intents WHERE state = 'pending' ORDER BY created_at, id LIMIT 1 FOR UPDATE");
        $calls = [];
        check($other->run($record) === 1 && count($calls) === 1 && $calls[0] !== $locked && $cleared($locked, 'pending', 0),
            'peer skips a locked pending row');
    } finally {
        $db->rollBack();
    }
} finally {
    $db->statement("DROP SCHEMA {$schema} CASCADE");
}
