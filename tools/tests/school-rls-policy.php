<?php

declare(strict_types=1);

/** Run in the disposable PG19 runner. An already provisioned database needs its two school LOGIN credentials. */
function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

function query(PDO $db, string $sql, array $values = []): PDOStatement
{
    $stmt = $db->prepare($sql);
    $stmt->execute($values);

    return $stmt;
}

function tenant(PDO $runtime, string $type, string $id): void
{
    $runtime->beginTransaction();
    query($runtime, "SELECT set_config('edufy.tenant_type', ?, true), set_config('edufy.tenant_id', ?, true)", [$type, $id]);
}

function expectDenied(PDO $runtime, string $sql, array $values, string $description): void
{
    if ($runtime->inTransaction()) {
        $runtime->exec('SAVEPOINT denied_write');
    }
    try {
        query($runtime, $sql, $values);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42501' || ! str_contains($e->getMessage(), 'row-level security')) {
            throw $e;
        }
        if ($runtime->inTransaction()) {
            $runtime->exec('ROLLBACK TO SAVEPOINT denied_write');
            $runtime->exec('RELEASE SAVEPOINT denied_write');
        }
        echo "PASS $description (42501)\n";

        return;
    }
    throw new RuntimeException("$description unexpectedly succeeded");
}

function verifyRole(PDO $db, string $login, string $role): void
{
    $actual = $db->query('SELECT session_user, current_user, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
    check($actual->fetch(PDO::FETCH_NUM) === [$login, $role, false, false], "$login as $role, neither superuser nor BYPASSRLS");
}

function planNodes(array $node): Generator
{
    yield $node;
    foreach ($node['Plans'] ?? [] as $child) {
        yield from planNodes($child);
    }
}

function verifyPlan(array $plan): void
{
    $params = $conditions = [];
    foreach (planNodes($plan[0]['Plan']) as $node) {
        if (($node['Parent Relationship'] ?? '') === 'InitPlan' && $node['Actual Loops'] === 1
            && preg_match('/returns (\$\d+)/', $node['Subplan Name'], $matches)) {
            $params[] = $matches[1];
        }
        if (in_array($node['Index Name'] ?? '', ['org_calendar_days_school_id_index', 'org_calendar_days_scope_uniq'], true)
            && preg_match('/school_id = (\$\d+)/', $node['Index Cond'] ?? '', $matches)) {
            $conditions[] = $matches[1];
        }
        if (str_contains($node['Filter'] ?? '', 'current_setting')) {
            throw new RuntimeException('Per-row current_setting in scan filter');
        }
    }
    check($plan[0]['Plan']['Actual Rows'] === 1 && array_intersect($params, $conditions) !== [],
        'One pilot row, school_id index condition uses the parameter of a once-executed InitPlan');
}

$database = getenv('EDUFY_DB_DATABASE');
if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($database) || ! preg_match('/^edufy_[a-z0-9_]+_test$/D', $database)) {
    throw new RuntimeException('A disposable Edufy test database is required');
}
$dsn = 'pgsql:host='.getenv('EDUFY_DB_HOST').';port='.(getenv('EDUFY_DB_PORT') ?: 5432).';dbname='.$database;
if (! getenv('EDUFY_DB_PASSWORD_SCHOOL_RUNTIME') && ! getenv('EDUFY_DB_PASSWORD_SCHOOL_MIGRATOR')) {
    // Provisioning rotates cluster-wide LOGIN credentials. Only bootstrap an empty disposable cluster.
    $server = new PDO('pgsql:host='.getenv('EDUFY_DB_HOST').';port='.(getenv('EDUFY_DB_PORT') ?: 5432).';dbname=postgres',
        getenv('EDUFY_DB_ADMIN_USER'), getenv('EDUFY_DB_ADMIN_PASSWORD'));
    check($database === 'edufy_'.getenv('TEST_RUN_ID').'_test'
        && (int) $server->query("SELECT count(*) FROM pg_database WHERE NOT datistemplate AND datname <> 'postgres'")->fetchColumn() === 0
        && (int) $server->query("SELECT count(*) FROM pg_roles WHERE rolname NOT LIKE 'pg\_%' AND rolname <> current_user")->fetchColumn() === 0,
        'Empty run-owned PostgreSQL cluster');
    $cli = dirname(__DIR__).'/bin/db';
    $roles = proc_open([PHP_BINARY, $cli, 'roles'], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $plan = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($roles) === 0, 'Read the provisioning role plan');
    foreach (json_decode($plan, true, flags: JSON_THROW_ON_ERROR)['roles'] as $role) {
        if ($role['login']) {
            putenv('EDUFY_DB_PASSWORD_'.strtoupper($role['role']).'='.bin2hex(random_bytes(18)));
        }
    }
    foreach ([['provision'], ['migrate', 'school']] as $args) {
        $process = proc_open([PHP_BINARY, $cli, ...$args], [1 => STDOUT, 2 => STDERR], $pipes);
        check(proc_close($process) === 0, implode(' ', $args));
    }
}
$admin = new PDO($dsn, getenv('EDUFY_DB_ADMIN_USER'), getenv('EDUFY_DB_ADMIN_PASSWORD'));
$admin->exec('SET search_path = school');
$runtime = new PDO($dsn, 'school_runtime', getenv('EDUFY_DB_PASSWORD_SCHOOL_RUNTIME'));
$owner = new PDO($dsn, 'school_migrator', getenv('EDUFY_DB_PASSWORD_SCHOOL_MIGRATOR'));
$owner->exec('SET ROLE school_owner');
verifyRole($runtime, 'school_runtime', 'school_runtime');
verifyRole($owner, 'school_migrator', 'school_owner');
check(intdiv((int) $runtime->query('SHOW server_version_num')->fetchColumn(), 10000) === 19, 'PostgreSQL 19');
check($runtime->query("SELECT relrowsecurity AND relforcerowsecurity AND pg_get_userbyid(relowner) = 'school_owner'
    FROM pg_class WHERE oid = 'school.org_calendar_days'::regclass")->fetchColumn() === true, 'RLS enabled and forced on school_owner table');
check($runtime->query("SELECT cmd = 'ALL' AND permissive = 'PERMISSIVE' AND roles = '{public}'
    AND length(qual) > 0 AND length(with_check) > 0 FROM pg_policies
    WHERE schemaname = 'school' AND tablename = 'org_calendar_days' AND policyname = 'org_calendar_days_school_isolation'")->fetchColumn() === true,
    'Public ALL policy has USING and WITH CHECK');

[$a, $b, $yearA, $yearB] = $admin->query('SELECT gen_random_uuid() FROM generate_series(1, 4)')->fetchAll(PDO::FETCH_COLUMN);
$count = 'SELECT count(*) FROM school.org_calendar_days';
$insert = "INSERT INTO school.org_calendar_days (id, school_id, academic_year_id, date, day_type)
    VALUES (gen_random_uuid(), ?, ?, DATE '2025-01-01', 'event')";
try {
    $admin->beginTransaction();
    foreach ([$a => $yearA, $b => $yearB] as $school => $year) {
        query($admin, "INSERT INTO school.org_schools (id, name) VALUES (?, 'T27')", [$school]);
        query($admin, "INSERT INTO school.org_academic_years (id, school_id, name, starts_on, ends_on)
            VALUES (?, ?, '2026', '2026-01-01', '2026-12-31')", [$year, $school]);
        query($admin, "INSERT INTO school.org_calendar_days (id, school_id, academic_year_id, date, day_type)
            SELECT gen_random_uuid(), ?, ?, DATE '2026-01-01' + n, 'event' FROM generate_series(0, 364) n", [$school, $year]);
    }
    $admin->commit();
    $admin->exec('ANALYZE school.org_calendar_days');
    $row = "SELECT id FROM school.org_calendar_days WHERE school_id = ? AND date = '2026-10-15'";
    $rowA = query($admin, $row, [$a])->fetchColumn();
    $rowB = query($admin, $row, [$b])->fetchColumn();

    check((int) $owner->query($count)->fetchColumn() === 0, 'FORCE hides seeded rows from table owner');
    check((int) $runtime->query($count)->fetchColumn() === 0, 'Missing GUC hides seeded rows');
    expectDenied($runtime, $insert, [$a, $yearA], 'Insert without GUC');
    foreach (['platform', 'school'] as $type) {
        tenant($runtime, $type, '');
        check((int) $runtime->query($count)->fetchColumn() === 0, "$type with empty id sees zero rows");
        $runtime->commit();
    }

    tenant($runtime, 'school', $a);
    $schools = $runtime->query('SELECT school_id FROM school.org_calendar_days')->fetchAll(PDO::FETCH_COLUMN);
    check(count($schools) === 365 && array_unique($schools) === [$a], 'School A sees exactly its seeded rows');
    check((int) query($runtime, "$count WHERE school_id = ?", [$b])->fetchColumn() === 0, 'Explicit B predicate sees zero rows');
    expectDenied($runtime, $insert, [$b, $yearB], 'Insert into school B');
    expectDenied($runtime, 'UPDATE school.org_calendar_days SET school_id = ? WHERE id = ?', [$b, $rowA], 'Move A row into B');
    check(query($runtime, 'DELETE FROM school.org_calendar_days WHERE id = ?', [$rowB])->rowCount() === 0, 'Delete of B row affects zero rows');

    $explain = "EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) SELECT id, date, day_type FROM school.org_calendar_days WHERE date = '2026-10-15'";
    $natural = $runtime->query($explain)->fetchColumn();
    verifyPlan(json_decode($natural, true, flags: JSON_THROW_ON_ERROR));
    $runtime->exec('SET LOCAL enable_seqscan = off');
    verifyPlan(json_decode($runtime->query($explain)->fetchColumn(), true, flags: JSON_THROW_ON_ERROR));
    $runtime->commit();
    check((int) $runtime->query($count)->fetchColumn() === 0, 'COMMIT clears tenant visibility');
    tenant($runtime, 'school', $b);
    check(query($runtime, $row, [$b])->fetchColumn() === $rowB, 'B still sees its original row');
    $runtime->commit();
} finally {
    foreach ([$runtime, $admin] as $connection) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
    $admin->beginTransaction();
    foreach (['org_calendar_days' => 'school_id', 'org_academic_years' => 'school_id', 'org_schools' => 'id'] as $table => $column) {
        query($admin, "DELETE FROM school.$table WHERE $column IN (?, ?)", [$a, $b]);
    }
    $admin->commit();
}

$directory = dirname(__DIR__, 2).'/storage/hybrid/modernization/T27';
if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
    throw new RuntimeException('Cannot create receipt directory');
}
check(file_put_contents($directory.'/rls-explain.json', $natural."\n") !== false, 'Saved unhinted EXPLAIN ANALYZE with buffers');
