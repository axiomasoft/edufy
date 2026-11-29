<?php

declare(strict_types=1);

use Edufy\Testing\TestResourceGuard;

use function EdufyTools\admin;
use function EdufyTools\login;
use function EdufyTools\passwordEnv;
use function EdufyTools\plannedRoles;

$root = dirname(__DIR__, 2);
require $root.'/packages/testing/src/TestResourceGuard.php';
require $root.'/tools/bin/db';

function check(bool $ok, string $description): void
{
    if (! $ok) {
        throw new RuntimeException($description);
    }

    echo "PASS {$description}\n";
}

function runDb(string $arguments): void
{
    passthru(escapeshellarg(PHP_BINARY).' tools/bin/db '.$arguments, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException("db {$arguments} failed ({$exitCode})");
    }
}

function expectDenied(PDO $connection, string $sql, string $description): void
{
    $state = null;
    try {
        $connection->query($sql);
    } catch (PDOException $error) {
        $state = $error->errorInfo[0] ?? null;
    }
    check($state === '42501', $description);
}

/** @param array<string, int> $counts */
function checkDiagnostics(PDO $connection, string $role, array $counts, int $minimumAge, int $maximumAge): void
{
    $rows = $connection->query('SELECT * FROM integration.consumer_diagnostics_v1()')->fetchAll();
    check(count($rows) === 1 && array_keys($rows[0]) === [...array_keys($counts), 'oldest_pending_age_seconds'],
        "{$role} receives exactly six aggregate fields in one row");

    $age = (int) $rows[0]['oldest_pending_age_seconds'];
    unset($rows[0]['oldest_pending_age_seconds']);
    check(array_map('intval', $rows[0]) === $counts, "{$role} sees only its own delivery counts");
    check($age >= $minimumAge && $age <= $maximumAge, "{$role} reports the expected oldest pending age");
}

try {
    if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || getenv('EDUFY_DB_DATABASE') !== TestResourceGuard::databaseName()) {
        throw new RuntimeException('a disposable edufy_<TEST_RUN_ID>_test database is required');
    }

    chdir($root);
    putenv('DB_URL');
    putenv('REDIS_URL');
    foreach (plannedRoles()['roles'] as $role) {
        if ($role['login']) {
            $variable = passwordEnv($role['role']);
            if (! getenv($variable)) {
                putenv($variable.'='.bin2hex(random_bytes(18)));
            }
        }
    }
    runDb('provision');
    runDb('migrate all');
    runDb('matrix');

    $db = admin();
    echo 'PostgreSQL '.$db->query('SHOW server_version')->fetchColumn()."\n";
    $signature = $db->query(<<<'SQL'
SELECT pg_catalog.pg_get_userbyid(proowner) AS owner, prosecdef,
       pg_catalog.array_to_json(proconfig)::text AS config,
       pg_catalog.pg_get_function_result(oid) AS result
FROM pg_catalog.pg_proc
WHERE oid = 'integration.consumer_diagnostics_v1()'::regprocedure
SQL)->fetch();
    check($signature['owner'] === 'integration_owner' && $signature['prosecdef'] === true
        && json_decode($signature['config'], true) === ['search_path=pg_catalog, integration, pg_temp'],
        'pg_proc confirms integration_owner, SECURITY DEFINER and the protected search_path');

    $counts = ['pending_ready' => 0, 'pending_out_of_order' => 0, 'leased' => 0, 'dead_exhausted' => 0, 'dead_quarantined' => 0];
    $columns = [...array_keys($counts), 'oldest_pending_age_seconds'];
    check($signature['result'] === 'TABLE('.implode(' bigint, ', $columns).' bigint)', 'all six output columns are bigint');

    $catalogFile = tempnam(sys_get_temp_dir(), 'delivery-diagnostics-');
    if ($catalogFile === false) {
        throw new RuntimeException('could not create a temporary catalog file');
    }
    try {
        runDb('catalog --out='.escapeshellarg($catalogFile));
        runDb('verify --catalog='.escapeshellarg($catalogFile));
    } finally {
        unlink($catalogFile);
    }

    $school = login('school_runtime');
    $notifications = login('notifications_runtime');
    checkDiagnostics($school, 'school_runtime with no test deliveries', $counts, 0, 0);

    expectDenied($school, 'SELECT * FROM integration.deliveries', 'school_runtime direct delivery SELECT denied with 42501');
    expectDenied(login('school_migrator'), 'SELECT * FROM integration.consumer_diagnostics_v1()', 'school_migrator execution denied with 42501');
    $db->exec('SET ROLE school_runtime');
    try {
        expectDenied($db, 'SELECT * FROM integration.consumer_diagnostics_v1()', 'non-runtime session_user denied even with SET ROLE school_runtime');
    } finally {
        $db->exec('RESET ROLE');
    }

    $fixture = 't26_'.bin2hex(random_bytes(8));
    $schoolKey = 'school.'.$fixture;
    $notificationsKey = 'notify.'.$fixture;
    $insertPublication = $db->prepare(<<<'SQL'
INSERT INTO integration.publications (producer, event_id, name, version, recipients, payload)
VALUES ('journal', pg_catalog.gen_random_uuid(), ?, 1, ARRAY[?]::text[], '{"diagnostics_fixture": true}')
RETURNING event_id
SQL);
    $insertDelivery = $db->prepare(<<<'SQL'
INSERT INTO integration.deliveries
    (event_id, consumer_key, producer, state, disposition, available_at, lease_token, lease_expires_at, last_error)
VALUES (?, ?, 'journal', ?, ?, pg_catalog.clock_timestamp() + ?::integer * interval '1 second',
    CASE WHEN ? = 'leased' THEN pg_catalog.gen_random_uuid() END,
    CASE WHEN ? = 'leased' THEN pg_catalog.clock_timestamp() + interval '1 minute' END, ?)
SQL);
    try {
        foreach ([[$school, $schoolKey], [$notifications, $notificationsKey]] as [$connection, $key]) {
            $connection->prepare('SELECT integration.regconsumer(?)')->execute([$key]);
        }

        $schoolRows = [
            ['pending', null, -125],
            ['pending', null, 3600],
            ['pending', 'out_of_order', -3600],
            ['leased', null, -3600],
            ['dead', 'exhausted', -3600],
            ['dead', 'unknown_version', -3600],
        ];
        $notificationsRows = [
            ['pending', null, -600],
            ['pending', null, -450],
            ['pending', null, -300],
            ['pending', 'out_of_order', -5000],
            ['pending', 'out_of_order', -4000],
            ['leased', null, -3600],
            ['leased', null, -3600],
            ['dead', 'exhausted', -3600],
            ['dead', null, -3600],
            ['dead', 'unknown_version', -3600],
            ['dead', 'quarantined', -3600],
        ];
        foreach ([$schoolKey => $schoolRows, $notificationsKey => $notificationsRows] as $key => $rows) {
            foreach ($rows as [$state, $disposition, $availableInSeconds]) {
                $insertPublication->execute([$fixture, $key]);
                $eventId = $insertPublication->fetchColumn();
                $insertDelivery->execute([
                    $eventId, $key, $state, $disposition, $availableInSeconds, $state, $state,
                    $disposition === null ? null : 'fixture error details',
                ]);
            }
        }

        $schoolCounts = ['pending_ready' => 2, 'pending_out_of_order' => 1, 'leased' => 1, 'dead_exhausted' => 1, 'dead_quarantined' => 1];
        $notificationsCounts = ['pending_ready' => 3, 'pending_out_of_order' => 2, 'leased' => 2, 'dead_exhausted' => 2, 'dead_quarantined' => 2];
        checkDiagnostics($school, 'school_runtime', $schoolCounts, 120, 240);
        checkDiagnostics($notifications, 'notifications_runtime', $notificationsCounts, 600, 720);

        $db->prepare("UPDATE integration.deliveries SET available_at = pg_catalog.clock_timestamp() + interval '1 hour'
            WHERE consumer_key = ? AND state = 'pending' AND disposition IS NULL")->execute([$schoolKey]);
        checkDiagnostics($school, 'school_runtime with only future and gap pending rows', $schoolCounts, 0, 0);

        $claim = $school->prepare('SELECT event_id, lease_token FROM integration.claimdelivery(?)');
        $claim->execute([$schoolKey]);
        $delivery = $claim->fetch();
        check($delivery !== false, 'school_runtime reclaims the previously out-of-order delivery');
        $school->prepare('SELECT integration.retrydelivery(?, ?, ?)')
            ->execute([$delivery['event_id'], $schoolKey, $delivery['lease_token']]);

        $schoolCounts['pending_ready']++;
        $schoolCounts['pending_out_of_order']--;
        // Advance the retry past its backoff without waiting for the jittered delay.
        $db->prepare("UPDATE integration.deliveries SET available_at = pg_catalog.clock_timestamp() - interval '6 minutes'
            WHERE event_id = ? AND consumer_key = ?")->execute([$delivery['event_id'], $schoolKey]);
        checkDiagnostics($school, 'school_runtime after retrying the gap delivery', $schoolCounts, 360, 480);
    } finally {
        $db->prepare('DELETE FROM integration.deliveries WHERE consumer_key IN (?, ?)')->execute([$schoolKey, $notificationsKey]);
        $db->prepare("DELETE FROM integration.publications WHERE producer = 'journal' AND name = ?")->execute([$fixture]);
        $db->prepare('DELETE FROM integration.consumers WHERE consumer_key IN (?, ?)')->execute([$schoolKey, $notificationsKey]);
    }

    echo "delivery-diagnostics: all checks passed\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'delivery-diagnostics: '.$error->getMessage()."\n");
    exit(1);
}
