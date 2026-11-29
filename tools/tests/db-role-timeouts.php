<?php

declare(strict_types=1);

use function EdufyTools\login;
use function EdufyTools\plannedRoles;
use function EdufyTools\readJson;
use function EdufyTools\roleSettings;
use function EdufyTools\roleTimeoutBudgets;
use function EdufyTools\root;
use function EdufyTools\timeoutMilliseconds;

// Run after db provision against a test database, with EDUFY_DB_* and the three school LOGIN credentials set.
require __DIR__.'/../bin/db';

$require = static function (bool $ok, string $message): void {
    if (! $ok) {
        throw new RuntimeException($message);
    }
};
$expectSqlState = static function (PDO $db, string $sql, string $expected): void {
    try {
        $db->query($sql);
    } catch (PDOException $error) {
        $state = $error->errorInfo[0] ?? $error->getCode();
        if ($state !== $expected) {
            throw new RuntimeException("Expected SQLSTATE {$expected}, got {$state} for {$sql}", 0, $error);
        }

        return;
    }
    throw new RuntimeException("Expected SQLSTATE {$expected}, but {$sql} succeeded");
};

$budgets = readJson(root().'/architecture/manifests/resource-budgets.json');
$student = array_filter($budgets['process_allocations'], static fn (array $entry): bool => $entry['runtime'] === 'student');
$processes = array_column($student, null, 'process');
$require(count($student) === 2 && count($processes) === 2, 'Expected exactly two student process allocations');
foreach (['http' => [2, 128], 'console' => [1, 256]] as $process => [$concurrency, $memory]) {
    $allocation = $processes[$process] ?? [];
    $require(
        ($allocation['connection_cap'] ?? null) === 0 && ($allocation['connections_per_process'] ?? null) === 0
        && ($allocation['replicas'] ?? null) === 1 && ($allocation['php_memory_mb'] ?? null) === $memory
        && ($allocation['max_concurrent_processes'] ?? null) === $concurrency
        && ($allocation['status'] ?? null) === 'hypothesis_unmeasured',
        "Unexpected student {$process} allocation",
    );
}
$require($budgets['total_budgeted_connections'] === 121 && $budgets['unallocated_connections'] === 29, 'Unexpected aggregate connection budget');
$timeouts = roleTimeoutBudgets();
echo "PASS student http and console budgets, 121 budgeted connections and six positive integer role deadlines\n";

$runtime = login('school_runtime');
$loginRoles = array_filter(plannedRoles()['roles'], static fn (array $role): bool => $role['login']);
$require(count($loginRoles) === 36, 'Expected 36 planned LOGIN roles');
$configs = $runtime->query('SELECT rolname, array_to_json(rolconfig)::text FROM pg_roles WHERE rolcanlogin')->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ($loginRoles as $role) {
    $name = $role['role'];
    $require(array_key_exists($name, $configs), "Missing LOGIN role {$name}");
    $settings = roleSettings($configs[$name]);
    foreach ($timeouts[$role['kind']] as $guc => $ms) {
        $actual = $settings[$guc] ?? null;
        $require(timeoutMilliseconds($actual) === $ms, "{$name} {$guc}: expected {$ms}ms, got ".($actual ?? 'no role default'));
    }
}
echo "PASS pg_roles timeout defaults for all 36 LOGIN roles\n";

$shownDefaults = [
    'runtime' => ['statement_timeout' => '5s', 'lock_timeout' => '1s', 'idle_in_transaction_session_timeout' => '10s'],
    'maintenance' => ['statement_timeout' => '1min', 'lock_timeout' => '2s', 'idle_in_transaction_session_timeout' => '30s'],
];
$shownDefaults['migrator'] = $shownDefaults['maintenance'];
foreach ($shownDefaults as $kind => $values) {
    $name = 'school_'.$kind;
    $db = $kind === 'runtime' ? $runtime : login($name);
    $require($db->query('SELECT session_user')->fetchColumn() === $name, "Expected LOGIN as {$name}");
    foreach ($values as $guc => $expected) {
        $actual = $db->query("SHOW {$guc}")->fetchColumn();
        $require($actual === $expected, "{$name} {$guc}: expected {$expected}, got {$actual}");
    }
    echo "PASS fresh {$name} LOGIN defaults ".implode(' / ', $values)."\n";
    unset($db);
}

$runtime->beginTransaction();
try {
    $runtime->exec("SET LOCAL statement_timeout = '100ms'");
    $expectSqlState($runtime, 'SELECT pg_sleep(0.5)', '57014');
} finally {
    $runtime->rollBack();
}
$require($runtime->query('SHOW statement_timeout')->fetchColumn() === '5s', 'ROLLBACK did not restore statement_timeout to 5s');
echo "PASS statement_timeout enforced with SQLSTATE 57014 and restored after ROLLBACK\n";

$contender = login('school_runtime');
$runtime->beginTransaction();
try {
    $runtime->query('SELECT pg_advisory_xact_lock(9910901)');
    $start = hrtime(true);
    $expectSqlState($contender, 'SELECT pg_advisory_xact_lock(9910901)', '55P03');
    $elapsed = (hrtime(true) - $start) / 1e9;
} finally {
    $runtime->rollBack();
}
$require($elapsed >= 0.95 && $elapsed <= 2.5, sprintf('Expected the 1s lock_timeout, waited %.3fs', $elapsed));
printf("PASS role lock_timeout enforced with SQLSTATE 55P03 after %.3fs\n", $elapsed);
