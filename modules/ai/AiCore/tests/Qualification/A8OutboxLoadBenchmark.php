<?php

declare(strict_types=1);

namespace AiCore\Tests\Qualification;

use PDO;
use PDOStatement;
use RuntimeException;

// Standalone, disposable transport fixture. Only the Unix socket is shared with the host.
final class A8OutboxLoadBenchmark
{
    private const STEADY = 120;
    private const BURST = 30;
    private const END = self::STEADY + self::BURST;
    private const STEADY_MESSAGES = self::STEADY * 10;
    private const MESSAGES = self::STEADY_MESSAGES + self::BURST * 50;
    private const NS = 1_000_000_000;

    public static function run(string $out): void
    {
        $socket = getcwd().'/storage/hybrid/a8'.bin2hex(random_bytes(3));
        if (! mkdir($socket, 0700)) {
            throw new RuntimeException('Cannot create private socket directory');
        }

        $server = proc_open([
            'docker', 'run', '--rm', '--network', 'none', '--user', posix_getuid().':'.posix_getgid(),
            '-v', $socket.':/var/run/postgresql', '-e', 'POSTGRES_PASSWORD='.bin2hex(random_bytes(24)),
            'postgres:19.0-trixie', '-c', 'listen_addresses=',
        ], [1 => STDOUT, 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($server)) {
            throw new RuntimeException('Cannot start PostgreSQL');
        }

        try {
            // The entrypoint starts a temporary server during initdb. Wait for PID 1.
            while (($line = fgets($pipes[2])) !== false) {
                if (preg_match('/\[1\] LOG:\s+database system is ready to accept connections/', $line)) {
                    $db = self::connect($socket);
                    $metrics = self::exercise($db, $socket);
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
                fwrite(STDERR, $line);
            }

            throw new RuntimeException('PostgreSQL did not reach readiness');
        } finally {
            unset($db);
            proc_terminate($server, SIGINT);
            fpassthru($pipes[2]);
            proc_close($server);
            rmdir($socket);
        }
    }

    private static function query(PDO $db, string $sql): PDOStatement
    {
        return $db->query($sql) ?: throw new RuntimeException('PostgreSQL query failed');
    }

    private static function connect(string $socket): PDO
    {
        $db = new PDO("pgsql:host=$socket;dbname=postgres;user=postgres", options: [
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
        $remaining = $target - hrtime(true);
        if ($remaining > 0) {
            time_nanosleep(intdiv($remaining, self::NS), $remaining % self::NS);
        }
    }

    public static function reader(string $socket, string $pool): void
    {
        $db = self::connect($socket);
        $scope = match ($pool) {
            'A' => 'origin_scope_id = 1',
            'B-T' => 'origin_scope_id <> 1',
            'crisis' => 'true',
            default => throw new RuntimeException('Unknown reader'),
        };
        $table = $pool === 'crisis' ? 'crisis_outbox' : 'carrier_outbox';
        // Record every publication before receiver deduplication. Never use inbox
        // cardinality alone as evidence of exactly one publication.
        $relay = $db->prepare(<<<SQL
            WITH claimed AS (
                SELECT id FROM $table
                WHERE relayed_at IS NULL AND $scope
                ORDER BY id LIMIT 20 FOR UPDATE SKIP LOCKED
            ), sent AS (
                UPDATE $table o SET epoch = epoch + 1, relayed_at = clock_timestamp()
                FROM claimed c WHERE o.id = c.id
                RETURNING o.id, o.epoch, o.origin_scope_id, o.student_id
            ), published AS (
                INSERT INTO publications
                SELECT id, epoch, origin_scope_id, student_id, '$pool', pg_backend_pid(), clock_timestamp()
                FROM sent RETURNING event_id, school, student
            )
            INSERT INTO inbox SELECT event_id, school, student, clock_timestamp() FROM published
            ON CONFLICT (event_id) DO NOTHING
            SQL);
        echo "ready\n";
        $start = (int) fgets(STDIN);
        if ($start <= 0) {
            throw new RuntimeException('Missing producer start');
        }
        $pause = $start + self::STEADY * self::NS;
        $paused = false;
        $finished = false;
        while (hrtime(true) < $start + (self::END + 61) * self::NS) {
            if ($pool === 'A' && ! $paused && hrtime(true) >= $pause) {
                $db->exec('UPDATE profile SET paused_at = clock_timestamp()');
                self::until(hrtime(true) + self::BURST * self::NS);
                $db->exec('UPDATE profile SET resumed_at = clock_timestamp()');
                $paused = true;
            }
            $relay->execute();
            if ($relay->rowCount() > 0) {
                continue;
            }
            if ($finished) {
                return;
            }
            if (hrtime(true) >= $start + self::END * self::NS) {
                // A final claim after observing producer completion covers a racing commit.
                $finished = (bool) self::query($db, 'SELECT done FROM profile')->fetchColumn();
            }
            $next = hrtime(true) + 37_000_000;
            self::until($pool === 'A' && ! $paused ? min($pause, $next) : $next);
        }
    }

    /** @return array<string, mixed> */
    private static function exercise(PDO $db, string $socket): array
    {
        $db->exec(<<<'SQL'
            CREATE TABLE profile (started_at timestamptz, paused_at timestamptz, resumed_at timestamptz, done boolean DEFAULT false);
            INSERT INTO profile DEFAULT VALUES;
            CREATE TABLE carrier_outbox (
                id int PRIMARY KEY, origin_scope_id int NOT NULL, student_id int NOT NULL,
                phase text NOT NULL, occurred_at timestamptz DEFAULT clock_timestamp(),
                epoch int DEFAULT 0, relayed_at timestamptz
            );
            CREATE INDEX pending ON carrier_outbox (id) WHERE relayed_at IS NULL;
            CREATE TABLE crisis_outbox (LIKE carrier_outbox INCLUDING ALL);
            CREATE TABLE publications (event_id int, epoch int, school int, student int, pool text, pid int, published_at timestamptz);
            CREATE TABLE inbox (event_id int PRIMARY KEY, school int, student int, received_at timestamptz);
            SQL);

        // Prove the second connection can make progress past a locked head.
        $db->exec("INSERT INTO carrier_outbox VALUES (-2,1,1,'probe'),(-1,2,1,'probe')");
        $db->beginTransaction();
        self::query($db, 'SELECT id FROM carrier_outbox WHERE id = -2 FOR UPDATE');
        $peer = self::connect($socket);
        $skipped = self::query($peer, 'SELECT id FROM carrier_outbox ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED')->fetchColumn();
        $db->rollBack();
        unset($peer);
        if ($skipped !== -1) {
            throw new RuntimeException('Locked head blocked the peer');
        }
        $db->exec('DELETE FROM carrier_outbox WHERE id < 0');

        $readers = [];
        try {
            foreach (['A', 'B-T', 'crisis'] as $pool) {
                $worker = proc_open([PHP_BINARY, __FILE__, '--reader', $socket, $pool],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
                if (! is_resource($worker)) {
                    throw new RuntimeException("Cannot launch $pool reader");
                }
                $readers[$pool] = [$worker, $pipes[0]];
                if (fgets($pipes[1]) !== "ready\n") {
                    throw new RuntimeException("$pool failed to start");
                }
                fclose($pipes[1]);
            }

            $normal = $db->prepare('INSERT INTO carrier_outbox (id, origin_scope_id, student_id, phase) VALUES (?, ?, ?, ?)');
            $probe = $db->prepare('INSERT INTO crisis_outbox (id, origin_scope_id, student_id, phase) VALUES (?, 1, ?, ?)');
            $db->exec("UPDATE profile SET started_at = clock_timestamp() + interval '1 second'");
            $start = hrtime(true) + self::NS;
            foreach ($readers as [, $pipe]) {
                fwrite($pipe, "$start\n");
                fclose($pipe);
            }
            $id = 0;
            for ($second = 0; $second < self::END; ++$second) {
                $phase = $second < self::STEADY ? 'steady' : 'burst';
                $rate = $phase === 'steady' ? 10 : 50;
                if ($second === 0 || $second === self::STEADY) {
                    echo "$phase: $rate messages/s + 1 school A crisis probe/s\n";
                }
                for ($slot = 0; $slot < $rate; ++$slot) {
                    self::until($start + $second * self::NS + intdiv($slot * self::NS, $rate));
                    $normal->execute([$id + 1, $id % 20 + 1, intdiv($id, 20) % 30 + 1, $phase]);
                    ++$id;
                    if ($slot === 0) {
                        $probe->execute([self::MESSAGES + $second + 1, $second % 30 + 1, $phase]);
                    }
                }
            }
            self::until($start + self::END * self::NS);
            $db->exec('UPDATE profile SET done = true');
            foreach ($readers as $pool => [$worker]) {
                if (proc_close($worker) !== 0) {
                    throw new RuntimeException("$pool reader failed");
                }
            }

            return ['skip_locked_peer_id' => $skipped] + self::measure($db);
        } finally {
            foreach ($readers as [$worker]) {
                if (is_resource($worker)) {
                    proc_terminate($worker);
                    proc_close($worker);
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private static function measure(PDO $db): array
    {
        /** @var array{pause_seconds: float, participants: int, duplicate_publications: int, school_a_backlog: int, reader_connections: int, ...} $summary */
        $summary = self::query($db, <<<'SQL'
            SELECT current_setting('server_version') AS postgres, started_at, paused_at, resumed_at,
                   extract(epoch FROM resumed_at - paused_at)::float8 AS pause_seconds,
                   (SELECT count(DISTINCT (origin_scope_id, student_id)) FROM carrier_outbox) AS participants,
                   (SELECT count(*) - count(DISTINCT event_id) FROM publications) AS duplicate_publications,
                   (SELECT count(*) FROM carrier_outbox WHERE origin_scope_id = 1 AND phase = 'burst'
                       AND occurred_at < resumed_at AND relayed_at >= resumed_at) AS school_a_backlog,
                   (SELECT count(DISTINCT pid) FROM publications) AS reader_connections
            FROM profile
            SQL)->fetch();
        /** @var list<array{id: int, school: int, phase: string, pool: ?string, latency_ms: ?float, elapsed_seconds: ?float, during_pause: ?bool, ...}> $rows */
        $rows = self::query($db, <<<'SQL'
            SELECT o.id, o.phase, o.origin_scope_id AS school, o.student_id AS student,
                   p.pool, p.pid, p.epoch, o.occurred_at, p.published_at, i.received_at,
                   extract(epoch FROM i.received_at - o.occurred_at)::float8 * 1000 AS latency_ms,
                   extract(epoch FROM i.received_at - started_at)::float8 AS elapsed_seconds,
                   (i.received_at BETWEEN paused_at AND resumed_at) AS during_pause
            FROM (TABLE carrier_outbox UNION ALL TABLE crisis_outbox) o CROSS JOIN profile
            LEFT JOIN publications p ON (p.event_id, p.school, p.student) = (o.id, o.origin_scope_id, o.student_id)
            LEFT JOIN inbox i ON (i.event_id, i.school, i.student) = (p.event_id, p.school, p.student)
            ORDER BY o.id
            SQL)->fetchAll();
        $seen = $samples = [];
        $last = $during = 0;
        foreach ($rows as $row) {
            if ($row['latency_ms'] === null || $row['elapsed_seconds'] === null) {
                continue;
            }
            $seen[$row['id']] = true;
            $last = max($last, $row['elapsed_seconds']);
            if ($row['pool'] === 'crisis') {
                $samples['crisis'][] = $row['latency_ms'];
                $samples['crisis_'.$row['phase']][] = $row['latency_ms'];
                $during += (int) $row['during_pause'];
            } elseif ($row['school'] === 2) {
                $samples[$row['phase']][] = $row['latency_ms'];
            }
        }
        foreach (['steady', 'burst', 'crisis', 'crisis_steady', 'crisis_burst'] as $key) {
            if (empty($samples[$key])) {
                throw new RuntimeException("Missing $key latency samples");
            }
            sort($samples[$key], SORT_NUMERIC);
            $summary[$key.'_samples'] = count($samples[$key]);
            $summary[$key.'_p99_ms'] = $samples[$key][(int) ceil(0.99 * count($samples[$key])) - 1];
        }
        $summary['crisis_during_pause'] = $during;
        $summary['lost_messages'] = count(array_diff(range(1, self::MESSAGES + self::END), array_keys($seen)));
        $summary['drain_seconds'] = round(max(0.0, $last - self::END), 6);
        $summary['school_b_p99_ratio'] = $summary['burst_p99_ms'] / $summary['steady_p99_ms'];
        $summary['passed'] = $summary['pause_seconds'] >= self::BURST && $summary['participants'] === 600
            && $summary['school_a_backlog'] === 75 && $summary['reader_connections'] === 3 && $during === self::BURST
            && $summary['steady_samples'] === 60 && $summary['burst_samples'] === 75
            && $summary['drain_seconds'] <= 60 && $summary['school_b_p99_ratio'] <= 1.2
            && $summary['lost_messages'] === 0 && $summary['duplicate_publications'] === 0
            && $summary['crisis_p99_ms'] < 5000 && $summary['crisis_burst_p99_ms'] < 5000;

        return $summary + ['time_series' => $rows];
    }
}

if (($argv[1] ?? '') === '--reader') {
    A8OutboxLoadBenchmark::reader($argv[2], $argv[3]);
} elseif (($argv[1] ?? '') === '--out' && isset($argv[2])) {
    A8OutboxLoadBenchmark::run($argv[2]);
} else {
    throw new RuntimeException('Expected --out PATH');
}
