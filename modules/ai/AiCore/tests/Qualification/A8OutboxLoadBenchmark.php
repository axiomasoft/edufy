<?php

declare(strict_types=1);

namespace AiCore\Tests\Qualification;

use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Pdo\Pgsql;
use PDOStatement;
use RuntimeException;

final class A8OutboxLoadBenchmark
{
    private const STEADY = 120;

    private const BURST = 30;

    private const NS = 1_000_000_000;

    private const SCHOOL_A = '00000000-0000-4000-8000-000000000001';

    private const CRISIS = 'aicore.crisis.detected';

    public static function run(string $out): void
    {
        require_once dirname(__DIR__, 5).'/vendor/autoload.php';
        $name = 'a8'.bin2hex(random_bytes(4));
        $socket = getcwd().'/storage/hybrid/'.$name;
        $server = null;
        $pipes = [];
        try {
            if (! mkdir($socket, 0700, true)) {
                throw new RuntimeException('Cannot create private socket directory');
            }
            $server = proc_open([
                'docker', 'run', '--name', $name, '--rm', '--network', 'none', '--user', posix_getuid().':'.posix_getgid(),
                '-v', $socket.':/var/run/postgresql', '-e', 'POSTGRES_PASSWORD='.bin2hex(random_bytes(24)),
                'postgres:19.0-trixie', '-c', 'listen_addresses=',
            ], [1 => STDERR, 2 => ['pipe', 'w']], $pipes);
            if (! is_resource($server)) {
                throw new RuntimeException('Cannot start PostgreSQL');
            }

            // The entrypoint starts a temporary server during initdb. Wait for PID 1.
            while (($line = fgets($pipes[2])) !== false) {
                fwrite(STDERR, $line);
                if (preg_match('/\[1\] LOG:\s+database system is ready to accept connections/', $line)) {
                    $metrics = self::exercise(self::connect($socket), $socket);
                    if (file_put_contents($out, json_encode($metrics, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n") === false) {
                        throw new RuntimeException('Cannot save A8 metrics');
                    }
                    unset($metrics['time_series']);
                    echo json_encode($metrics, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
                    if (! $metrics['passed']) {
                        throw new RuntimeException('A8 failed. Escalate broker decision for ADR review.');
                    }

                    return;
                }
            }

            throw new RuntimeException('PostgreSQL did not reach readiness');
        } finally {
            if (is_resource($server)) {
                proc_terminate($server, SIGINT);
                $read = [$pipes[2]];
                $write = $except = null;
                while (! feof($pipes[2]) && stream_select($read, $write, $except, 5) > 0) {
                    $line = fgets($pipes[2]);
                    if ($line !== false) {
                        fwrite(STDERR, $line);
                    }
                }
                if (! feof($pipes[2])) {
                    $cleanup = proc_open(['docker', 'rm', '-f', $name], [1 => STDERR, 2 => STDERR], $unused);
                    if (is_resource($cleanup)) {
                        proc_close($cleanup);
                    }
                    proc_terminate($server, SIGKILL);
                }
                stream_copy_to_stream($pipes[2], STDERR);
                fclose($pipes[2]);
                proc_close($server);
            }
            if (is_dir($socket)) {
                foreach (new \FilesystemIterator($socket) as $path => $file) {
                    unlink($path);
                }
                rmdir($socket);
            }
        }
    }

    private static function query(PDO $db, string $sql): PDOStatement
    {
        return $db->query($sql) ?: throw new RuntimeException('PostgreSQL query failed');
    }

    private static function connect(string $socket): Pgsql
    {
        $db = Pgsql::connect("pgsql:host=$socket;dbname=postgres;user=postgres", options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $version = self::query($db, 'SHOW server_version_num')->fetchColumn();
        if (! is_numeric($version) || intdiv((int) $version, 10000) !== 19) {
            throw new RuntimeException('PG19 required');
        }

        return $db;
    }

    private static function until(int $target): void
    {
        while (($remaining = $target - hrtime(true)) > 0) {
            time_nanosleep(intdiv($remaining, self::NS), $remaining % self::NS);
        }
    }

    private static function schema(PDO $db): void
    {
        $capsule = new Manager;
        $capsule->addConnection(['driver' => 'pgsql', 'database' => 'postgres']);
        $connection = $capsule->getConnection();
        $connection->setPdo($db);
        DB::swap($capsule->getDatabaseManager());
        Schema::swap($connection->getSchemaBuilder());
        try {
            foreach ([
                '2026_10_10_100000_create_transport_carriers',
                '2026_10_10_100200_delivery_fence_carriers',
                '2026_10_16_100000_preserve_carrier_origin_scope',
                '2026_11_30_000900_add_carrier_traceparent',
                '2026_12_15_100000_index_pending_carrier_outbox',
            ] as $migration) {
                $change = require dirname(__DIR__, 5)."/packages/outbox/database/migrations/$migration.php";
                if (! $change instanceof Migration || ! is_callable([$change, 'up'])) {
                    throw new RuntimeException("Invalid migration $migration");
                }
                $change->up();
            }
        } finally {
            DB::clearResolvedInstance('db');
            Schema::clearResolvedInstance('db.schema');
        }

        // Carrier timestamps use second precision. Keep subsecond instrumentation outside them.
        $db->exec(<<<'SQL'
            CREATE TABLE profile (started_at timestamptz, paused_at timestamptz, resumed_at timestamptz);
            INSERT INTO profile DEFAULT VALUES;
            CREATE TABLE a8_inputs (id uuid PRIMARY KEY, phase text, school int, student int, occurred_at timestamptz);
            CREATE TABLE a8_publications (event_id uuid, pool text, pid int, claimed_at timestamptz,
                published_at timestamptz DEFAULT clock_timestamp(), received_at timestamptz);
            CREATE TABLE a8_skips (pool text, phase text, skipped_at timestamptz DEFAULT clock_timestamp());
            LISTEN paused;
            SQL);
    }

    public static function reader(string $socket, string $pool): void
    {
        $db = self::connect($socket);
        $school = self::SCHOOL_A;
        $crisis = self::CRISIS;
        [$channel, $scope] = match ($pool) {
            'A' => ['a8_a', "name <> '$crisis' AND origin_scope_id = '$school'"],
            'B-T-1', 'B-T-2' => ['a8_shared', "name <> '$crisis' AND origin_scope_id <> '$school'"],
            'crisis' => ['a8_crisis', "name = '$crisis'"],
            default => throw new RuntimeException('Unknown reader'),
        };
        $db->exec("LISTEN $channel");
        $eligible = "relayed_at IS NULL AND status IN ('pending', 'delivering') AND $scope";
        // Same statement snapshot: an eligible row still visible when no lock was
        // acquired gives evidence of contention, without a separate probe workload.
        $claim = $db->prepare(<<<SQL
            WITH claimed AS (
                SELECT * FROM carrier_outbox WHERE $eligible
                ORDER BY id LIMIT 100 FOR UPDATE SKIP LOCKED
            )
            SELECT id, payload, statement_timestamp() AS claimed_at, false AS skipped FROM claimed
            UNION ALL
            SELECT id, NULL, NULL, true FROM (
                SELECT id FROM carrier_outbox WHERE $eligible AND NOT EXISTS (SELECT FROM claimed) LIMIT 1
            ) busy
            SQL);
        $skip = $db->prepare("INSERT INTO a8_skips (pool, phase) SELECT '$pool', phase FROM a8_inputs WHERE id = ?");
        $publish = $db->prepare(<<<SQL
            INSERT INTO a8_publications (event_id, pool, pid, claimed_at)
            VALUES (?, '$pool', pg_backend_pid(), ?)
            SQL);
        $mark = $db->prepare(<<<'SQL'
            UPDATE carrier_outbox SET relayed_at = clock_timestamp(), status = 'pending',
                claimed_at = NULL, claimed_by = NULL, updated_at = clock_timestamp()
            WHERE id = ? AND relayed_at IS NULL
            SQL);
        $receive = $db->prepare(<<<'SQL'
            WITH accepted AS (
                INSERT INTO carrier_inbox (id, event_id, consumer_key, processed_at)
                VALUES (uuidv7(), ?, 'a8', clock_timestamp()) ON CONFLICT (event_id, consumer_key) DO NOTHING
                RETURNING event_id
            )
            UPDATE a8_publications p SET received_at = clock_timestamp()
            FROM accepted WHERE p.event_id = accepted.event_id
            SQL);
        echo "ready\n";
        $paused = false;
        while (true) {
            // A waits through the burst, crisis through the entire drain deadline.
            $notification = $db->getNotify(PDO::FETCH_ASSOC, 65000);
            if ($notification === false) {
                throw new RuntimeException("Producer timeout in $pool");
            }
            $signal = $notification['payload'];
            if ($signal === 'pause' && $pool === 'A') {
                $db->exec('UPDATE profile SET paused_at = clock_timestamp(); NOTIFY paused');
                $paused = true;

                continue;
            }
            if ($paused) {
                if ($signal !== 'resume') {
                    throw new RuntimeException('Expected resume with first drain message');
                }
                $db->exec('UPDATE profile SET resumed_at = clock_timestamp()');
                $paused = false;
            }
            do {
                $db->beginTransaction();
                $claim->execute();
                /** @var list<array{id: string, claimed_at: string, skipped: bool}> $batch */
                $batch = $claim->fetchAll();
                foreach ($batch as $row) {
                    if ($row['skipped']) {
                        $skip->execute([$row['id']]);

                        continue;
                    }
                    $publish->execute([$row['id'], $row['claimed_at']]);
                    $mark->execute([$row['id']]);
                    $receive->execute([$row['id']]);
                }
                $db->commit();
            } while (count($batch) === 100);
            if ($signal === 'done') {
                return;
            }
        }
    }

    /** @return array<string, mixed> */
    private static function exercise(Pgsql $db, string $socket): array
    {
        self::schema($db);
        $readers = [];
        try {
            foreach (['A', 'B-T-1', 'B-T-2', 'crisis'] as $pool) {
                $worker = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, '--reader', $socket, $pool],
                    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
                if (! is_resource($worker)) {
                    throw new RuntimeException("Cannot launch $pool reader");
                }
                $readers[$pool] = $worker;
                try {
                    if (fgets($pipes[1]) !== "ready\n") {
                        throw new RuntimeException("$pool failed to start");
                    }
                } finally {
                    fclose($pipes[1]);
                }
            }

            $total = self::produce($db);
            $db->exec("NOTIFY a8_a, 'done'; NOTIFY a8_shared, 'done'; NOTIFY a8_crisis, 'done'");
            foreach ($readers as $pool => $worker) {
                if (proc_close($worker) !== 0) {
                    throw new RuntimeException("$pool reader failed");
                }
            }

            return self::measure($db, $total);
        } finally {
            foreach ($readers as $worker) {
                if (is_resource($worker)) {
                    proc_terminate($worker);
                    proc_close($worker);
                }
            }
        }
    }

    private static function produce(Pgsql $db): int
    {
        $insert = $db->prepare(<<<'SQL'
            WITH event AS (
                INSERT INTO carrier_outbox (id, name, owner_module, actor_type, payload, occurred_at,
                    next_attempt_at, created_at, updated_at, origin_scope_type, origin_scope_id)
                VALUES (uuidv7(), ?, 'aicore', 'system', ?::jsonb, statement_timestamp(),
                    now(), now(), now(), 'school', ?) RETURNING id
            ), recorded AS (
                INSERT INTO a8_inputs SELECT id, ?, ?, ?, statement_timestamp() FROM event
            )
            SELECT pg_notify(?, ?) WHERE ?::boolean
            SQL);
        $normal = $total = 0;
        $db->exec("UPDATE profile SET started_at = clock_timestamp() + interval '1 second'");
        $start = hrtime(true) + self::NS;
        foreach (['steady' => self::STEADY, 'burst' => self::BURST, 'drain' => 61] as $phase => $duration) {
            if ($phase === 'burst') {
                self::until($start + self::STEADY * self::NS);
                $db->exec("NOTIFY a8_a, 'pause'");
                if ($db->getNotify(PDO::FETCH_ASSOC, 5000) === false) {
                    throw new RuntimeException('School A did not pause');
                }
                $start = hrtime(true);
            } elseif ($phase === 'drain') {
                $start += self::BURST * self::NS;
            }
            $rate = $phase === 'burst' ? 50 : 10;
            for ($slot = 0; $slot < $duration * $rate; $slot++) {
                self::until($start + intdiv($slot * self::NS, $rate));
                $probe = $slot % $rate === 0 && $phase !== 'drain';
                foreach ($probe ? [false, true] : [false] as $crisis) {
                    $school = $crisis ? 1 : $normal % 20 + 1;
                    $student = $crisis ? intdiv($slot, $rate) % 30 + 1 : intdiv($normal, 20) % 30 + 1;
                    $channel = $crisis ? 'a8_crisis' : ($school === 1 ? 'a8_a' : 'a8_shared');
                    // JSONB text framing takes 12 bytes. Alternate sizes for every school.
                    $bytes = intdiv($normal, 20) % 2 === 0 ? (1024 - 12) / 2 : (8192 - 12) / 2;
                    $payload = '{"data":"'.bin2hex(random_bytes($bytes)).'"}';
                    $insert->execute([
                        $crisis ? self::CRISIS : 'aicore.session.updated', $payload,
                        sprintf('00000000-0000-4000-8000-%012d', $school), $phase, $school, $student, $channel,
                        $phase === 'drain' && $slot === 0 ? 'resume' : 'work',
                        $phase === 'burst' && $channel === 'a8_a' ? 'false' : 'true',
                    ]);
                    $normal += (int) ! $crisis;
                    $total++;
                }
                if ($phase === 'drain' && $slot % 10 === 9 && ! self::query($db, <<<'SQL'
                    SELECT EXISTS (SELECT FROM a8_inputs a LEFT JOIN carrier_inbox i ON i.event_id = a.id
                        WHERE a.phase = 'burst' AND i.id IS NULL)
                    SQL)->fetchColumn()) {
                    break;
                }
            }
        }

        return $total;
    }

    /** @return array<string, mixed> */
    private static function measure(PDO $db, int $total): array
    {
        /** @var array{pause_seconds: float, participants: int, duplicate_publications: int, school_a_backlog: int, reader_connections: int, burst_skips: int, steady_skips: int, drain_messages: int, drain_seconds: float, ...} $summary */
        $summary = self::query($db, <<<'SQL'
            SELECT current_setting('server_version') AS postgres, started_at, paused_at, resumed_at,
                   extract(epoch FROM resumed_at - paused_at)::float8 AS pause_seconds,
                   (SELECT count(DISTINCT (school, student)) FROM a8_inputs WHERE phase = 'steady') AS participants,
                   (SELECT count(*) - count(DISTINCT event_id) FROM a8_publications) AS duplicate_publications,
                   (SELECT count(*) FROM a8_inputs a JOIN a8_publications p ON p.event_id = a.id
                       WHERE school = 1 AND phase = 'burst' AND pool = 'A'
                       AND occurred_at < resumed_at AND claimed_at >= resumed_at) AS school_a_backlog,
                   (SELECT count(DISTINCT pid) FROM a8_publications) AS reader_connections,
                   (SELECT count(*) FROM a8_skips WHERE phase = 'steady') AS steady_skips,
                   (SELECT count(*) FROM a8_skips WHERE phase = 'burst') AS burst_skips,
                   (SELECT count(*) FROM a8_inputs WHERE phase = 'drain') AS drain_messages,
                   (SELECT extract(epoch FROM max(p.received_at) FILTER (WHERE a.phase = 'burst')
                       - min(a.occurred_at) FILTER (WHERE a.phase = 'drain'))::float8
                       FROM a8_inputs a JOIN a8_publications p ON p.event_id = a.id) AS drain_seconds
            FROM profile
            SQL)->fetch();
        /** @var list<array{id: string, school: int, phase: string, pool: ?string, latency_ms: ?float, db_ms: ?float, during_pause: ?bool, ...}> $rows */
        $rows = self::query($db, <<<'SQL'
            SELECT o.id, o.name, a.phase, a.school, a.student, octet_length(o.payload::text) AS payload_bytes,
                   p.pool, p.pid, a.occurred_at, p.claimed_at, p.published_at, p.received_at,
                   extract(epoch FROM p.received_at - a.occurred_at)::float8 * 1000 AS latency_ms,
                   extract(epoch FROM p.received_at - p.claimed_at)::float8 * 1000 AS db_ms,
                   (p.received_at BETWEEN paused_at AND resumed_at) AS during_pause
            FROM carrier_outbox o JOIN a8_inputs a ON a.id = o.id CROSS JOIN profile
            JOIN a8_publications p ON p.event_id = o.id JOIN carrier_inbox i ON i.event_id = p.event_id
            WHERE o.relayed_at IS NOT NULL ORDER BY o.id
            SQL)->fetchAll();
        $seen = $samples = [];
        $during = 0;
        foreach ($rows as $row) {
            if ($row['latency_ms'] === null || $row['db_ms'] === null) {
                continue;
            }
            $seen[$row['id']] = true;
            if ($row['pool'] === 'crisis') {
                $samples['crisis'][] = $row['latency_ms'];
                $samples['crisis_'.$row['phase']][] = $row['latency_ms'];
                $during += (int) $row['during_pause'];
            } elseif ($row['school'] === 2) {
                $samples[$row['phase']][] = $row['latency_ms'];
                $samples[$row['phase'].'_db'][] = $row['db_ms'];
            }
        }
        foreach (['steady', 'burst', 'steady_db', 'burst_db', 'crisis', 'crisis_steady', 'crisis_burst'] as $key) {
            if (empty($samples[$key])) {
                throw new RuntimeException("Missing $key latency samples");
            }
            sort($samples[$key], SORT_NUMERIC);
            $summary[$key.'_samples'] = count($samples[$key]);
            $summary[$key.'_p99_ms'] = $samples[$key][(int) ceil(0.99 * count($samples[$key])) - 1];
        }
        $summary['carrier_indexes'] = self::query($db, <<<'SQL'
            SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'carrier_outbox' ORDER BY indexname
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        $summary['crisis_during_pause'] = $during;
        $summary['lost_messages'] = $total - count($seen);
        if ($summary['steady_p99_ms'] <= 0 || $summary['steady_db_p99_ms'] <= 0) {
            throw new RuntimeException('Undefined school B baseline');
        }
        $summary['school_b_p99_ratio'] = $summary['burst_p99_ms'] / $summary['steady_p99_ms'];
        $summary['school_b_db_p99_ratio'] = $summary['burst_db_p99_ms'] / $summary['steady_db_p99_ms'];
        $summary['passed'] = $summary['pause_seconds'] >= self::BURST && $summary['participants'] === 600
            && $summary['school_a_backlog'] === 75 && $summary['reader_connections'] === 4 && $during === self::BURST
            && $summary['crisis_steady_samples'] === self::STEADY && $summary['crisis_burst_samples'] === self::BURST
            && $summary['steady_skips'] > 0 && $summary['burst_skips'] > 0 && $summary['drain_messages'] >= 10
            && $summary['steady_samples'] === 60 && $summary['burst_samples'] === 75
            && $summary['drain_seconds'] >= 0 && $summary['drain_seconds'] <= 60
            && $summary['school_b_p99_ratio'] <= 1.2 && $summary['school_b_db_p99_ratio'] <= 1.2
            && $summary['lost_messages'] === 0 && $summary['duplicate_publications'] === 0
            && $summary['crisis_p99_ms'] < 5000 && $summary['crisis_burst_p99_ms'] < 5000;

        return $summary + ['time_series' => $rows];
    }
}

if (PHP_SAPI === 'cli' && is_string($_SERVER['SCRIPT_FILENAME'] ?? null)
    && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    if (($argv[1] ?? '') === '--reader' && isset($argv[2], $argv[3])) {
        A8OutboxLoadBenchmark::reader($argv[2], $argv[3]);
    } elseif (($argv[1] ?? '') === '--out' && isset($argv[2])) {
        A8OutboxLoadBenchmark::run($argv[2]);
    } else {
        throw new RuntimeException('Expected --out PATH or --reader SOCKET POOL');
    }
}
