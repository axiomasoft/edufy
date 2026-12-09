<?php

declare(strict_types=1);

/**
 * K1 canonical-reference proof on a disposable database from tools/tests/k1-canonical-reference.sh.
 * Uses real LOGIN connections. Skip, empty discovery and fake are not a pass.
 *
 * Worker mode: php k1-canonical-reference.php worker <first-uuid> <second-uuid>
 */

use Edufy\Testing\TestResourceGuard;

$root = dirname(__DIR__, 2);
$autoload = $root.'/apps/school/vendor/autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "k1: missing {$autoload}\n");
    exit(2);
}
require $autoload;

if (($argv[1] ?? '') === 'worker') {
    exit(k1Worker($argv[2] ?? '', $argv[3] ?? ''));
}

$database = getenv('EDUFY_DB_DATABASE') ?: '';
$run = getenv('TEST_RUN_ID') ?: '';
try {
    $guardRun = TestResourceGuard::runId();
    $guardDatabase = TestResourceGuard::databaseName();
} catch (Throwable $error) {
    fwrite(STDERR, 'k1: '.$error->getMessage()."\n");
    exit(2);
}
if ($run !== $guardRun || $database !== $guardDatabase || ! str_contains($database, $guardRun)) {
    fwrite(STDERR, "k1: database must be {$guardDatabase}\n");
    exit(2);
}
if ((getenv('EDUFY_DB_DISPOSABLE') ?: '') !== '1') {
    fwrite(STDERR, "k1: EDUFY_DB_DISPOSABLE=1 is required\n");
    exit(2);
}

$host = getenv('EDUFY_DB_HOST') ?: '';
$port = getenv('EDUFY_DB_PORT') ?: '5432';
$pass = static function (string $role): string {
    $value = getenv('EDUFY_DB_PASSWORD_'.strtoupper($role));
    if (! is_string($value) || $value === '') {
        fwrite(STDERR, "k1: missing password for {$role}\n");
        exit(2);
    }

    return $value;
};
$pdo = static function (string $user, string $password) use ($host, $port, $database): PDO {
    $connection = new PDO("pgsql:host={$host};port={$port};dbname={$database}", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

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
$one = static function (PDO $connection, string $sql, array $args = []): mixed {
    $statement = $connection->prepare($sql);
    $statement->execute($args);
    $value = $statement->fetchColumn();

    return $value === false ? null : $value;
};
$countOf = static function (PDO $connection, string $sql, array $args = []): int {
    $statement = $connection->prepare($sql);
    $statement->execute($args);

    return (int) $statement->fetchColumn();
};

$admin = $pdo(getenv('EDUFY_DB_ADMIN_USER') ?: '', getenv('EDUFY_DB_ADMIN_PASSWORD') ?: '');
$school = $pdo('school_runtime', $pass('school_runtime'));
$identity = $pdo('identity_runtime', $pass('identity_runtime'));
$content = $pdo('content_runtime', $pass('content_runtime'));
$low = '00000000-0000-4000-8000-000000000001';
$high = 'ffffffff-ffff-4000-8000-000000000002';
$missing = 'aaaaaaaa-aaaa-4000-8000-000000000003';
$budgets = json_decode((string) file_get_contents($root.'/architecture/manifests/resource-budgets.json'), true);
$budgetLock = (int) ($budgets['deadlines_ms']['runtime_lock'] ?? 0);
$source = (string) $one($admin, "SELECT prosrc FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'identity' AND p.proname = 'assert_canonical_reference_v1'");
preg_match("/set_config\\('lock_timeout', '(\\d+)ms'/", $source, $timeout);
$check($budgetLock === 1000 && (int) ($timeout[1] ?? 0) === $budgetLock, 'function lock_timeout and deadlines_ms.runtime_lock are the same number');
$owner = (string) $one($admin, "SELECT pg_get_userbyid(p.proowner) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'identity' AND p.proname = 'assert_canonical_reference_v1'");
$config = (string) $one($admin, "SELECT array_to_json(p.proconfig)::text FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'identity' AND p.proname = 'assert_canonical_reference_v1'");
$returns = (string) $one($admin, "SELECT pg_get_function_result(p.oid) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'identity' AND p.proname = 'assert_canonical_reference_v1'");
$check($owner === 'identity_k1' && json_decode($config, true) === ['search_path=pg_catalog, pg_temp'] && $returns === 'void', 'definer function owner, search_path and void result');
$login = (string) $one($admin, "SELECT rolcanlogin::text FROM pg_roles WHERE rolname = 'identity_k1'");
$check($login === 'f' || $login === 'false' || $login === '0', 'identity_k1 is NOLOGIN');
$guard = (string) $one($admin, "SELECT prosrc FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace JOIN pg_class c ON c.relnamespace = n.oid WHERE n.nspname = 'school' AND c.relname = 'jrn_marks' AND p.proname = 'k1_guard_canonical_reference' LIMIT 1");
$trigger = (int) $one($admin, "SELECT count(*) FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace JOIN pg_proc p ON p.oid = t.tgfoid WHERE n.nspname = 'school' AND c.relname = 'jrn_marks' AND NOT t.tgisinternal AND p.proname = 'k1_guard_canonical_reference'");
$check($trigger === 1 && str_contains($guard, 'identity.assert_canonical_reference_v1') && ! str_contains($guard, 'users'), 'school trigger calls the guard and does not name the identity table');

$insertUser = static function (PDO $connection, string $id, string $email): void {
    $connection->prepare('INSERT INTO users (id, name, email, password, created_at, updated_at) VALUES (?::uuid, ?, ?, ?, now(), now())')->execute([$id, 'k1', $email, 'not-a-secret']);
};
$insertUser($identity, $low, 'k1-low@example.test');
$insertUser($identity, $high, 'k1-high@example.test');
$identity->prepare("INSERT INTO sessions (id, user_id, payload, last_activity) VALUES ('k1-session', ?::uuid, '', 1)")->execute([$low]);

$absentState = '';
$absentMessage = '';
try {
    $school->beginTransaction();
    $school->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$missing]);
    $school->commit();
} catch (PDOException $error) {
    if ($school->inTransaction()) {
        $school->rollBack();
    }
    $absentState = $sqlState($error);
    $absentMessage = $error->getMessage();
}
$check($absentState === '23503' && ! str_contains($absentMessage, 'account alias forbidden'), 'absent account is rejected without the alias text');

$contentState = null;
try {
    $content->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$high]);
} catch (PDOException $error) {
    $contentState = $sqlState($error);
}
$check($contentState === null, 'content_runtime can call K1 for a canonical account');

$otherState = '';
try {
    $school->exec('SELECT identity.idt_guard_canonical_reference()');
} catch (PDOException $error) {
    $otherState = $sqlState($error);
}
$usersState = '';
try {
    $school->exec('SELECT id FROM identity.users LIMIT 1');
} catch (PDOException $error) {
    $usersState = $sqlState($error);
}
$check($otherState === '42501' && $usersState === '42501', 'allowlisted LOGIN cannot execute another identity function or read identity rows');

// All provisioned service runtimes consume K1. Use a separate LOGIN for the two denial paths.
$foreignLogin = 'k1_'.bin2hex(random_bytes(12)).'_runtime';
$foreignIdent = quoteIdent($foreignLogin);
$foreignPassword = bin2hex(random_bytes(24));
$admin->exec("CREATE ROLE {$foreignIdent} LOGIN NOINHERIT PASSWORD ".$admin->quote($foreignPassword));
try {
    $admin->exec('GRANT CONNECT ON DATABASE '.quoteIdent($database).' TO '.$foreignIdent);
    $admin->exec("GRANT USAGE ON SCHEMA identity TO {$foreignIdent}");
    $foreign = $pdo($foreignLogin, $foreignPassword);
    $executePrivilege = "SELECT has_function_privilege(current_user, 'identity.assert_canonical_reference_v1(uuid)', 'EXECUTE')::int";
    $foreignExecute = (int) $one($foreign, $executePrivilege);
    $foreignState = '';
    try {
        $foreign->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$high]);
    } catch (PDOException $error) {
        $foreignState = $sqlState($error);
    }
    $check($foreignExecute === 0 && $foreignState === '42501', 'foreign runtime LOGIN is denied');

    $admin->exec("GRANT school_runtime TO {$foreignIdent} WITH INHERIT FALSE, SET TRUE");
    $foreign->exec('SET ROLE school_runtime');
    $schoolExecute = (int) $one($foreign, $executePrivilege);
    $setRoleState = '';
    $setRoleMessage = '';
    try {
        $foreign->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$high]);
    } catch (PDOException $error) {
        $setRoleState = $sqlState($error);
        $setRoleMessage = $error->getMessage();
    }
} finally {
    unset($foreign);
    $admin->exec("REVOKE USAGE ON SCHEMA identity FROM {$foreignIdent}");
    $admin->exec('REVOKE CONNECT ON DATABASE '.quoteIdent($database).' FROM '.$foreignIdent);
    $admin->exec("DROP ROLE {$foreignIdent}");
}
$definer = (string) $one($admin, "SELECT prosecdef::text FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'identity' AND p.proname = 'assert_canonical_reference_v1'");
$direct = false;
try {
    $school->beginTransaction();
    $school->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$high]);
    $school->commit();
    $direct = true;
} catch (PDOException $error) {
    if ($school->inTransaction()) {
        $school->rollBack();
    }
}
$check($schoolExecute === 1 && $setRoleState === '42501' && str_contains($setRoleMessage, 'canonical reference denied')
    && ($definer === 't' || $definer === 'true' || $definer === '1') && $direct && $owner === 'identity_k1',
    'session_user is the LOGIN; SET ROLE does not grant the call and current_user is the definer owner');

$admin->exec('GRANT TEMPORARY ON DATABASE '.quoteIdent($database).' TO school_runtime');
$spoofed = false;
$spoofState = '';
try {
    $school->exec('CREATE TEMP TABLE users (id uuid PRIMARY KEY, merged_into_id uuid)');
    $school->prepare('INSERT INTO pg_temp.users (id, merged_into_id) VALUES (?::uuid, ?::uuid)')->execute([$high, $low]);
    $school->exec("CREATE FUNCTION pg_temp.assert_canonical_reference_v1(account_id uuid) RETURNS void LANGUAGE plpgsql AS \$fn\$ BEGIN RAISE EXCEPTION 'spoofed'; END \$fn\$");
    $school->exec('SET search_path = pg_temp, public');
    $school->beginTransaction();
    $school->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$high]);
    $school->commit();
    $spoofed = true;
} catch (PDOException $error) {
    if ($school->inTransaction()) {
        $school->rollBack();
    }
    $spoofState = $sqlState($error).' '.$error->getMessage();
}
$school->exec('RESET search_path');
$admin->exec('REVOKE TEMPORARY ON DATABASE '.quoteIdent($database).' FROM school_runtime');
$check($spoofed, 'temp table and search_path do not spoof the guard'.($spoofed ? '' : ' '.$spoofState));

$admin->exec('CREATE TABLE school.k1_probe (id uuid PRIMARY KEY, account_low uuid, account_high uuid, note text)');
$admin->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON school.k1_probe TO school_runtime');
$admin->exec("CREATE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON school.k1_probe FOR EACH ROW EXECUTE FUNCTION school.k1_guard_canonical_reference('account_high', 'account_low')");

$probe = '11111111-1111-4111-8111-000000000010';
$write = static function (PDO $connection, string $id, string $left, string $right): void {
    $connection->beginTransaction();
    $connection->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$left]);
    $connection->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$right]);
    $connection->prepare('INSERT INTO k1_probe (id, account_low, account_high, note) VALUES (?::uuid, ?::uuid, ?::uuid, ?)')->execute([$id, $left, $right, 'new']);
    $connection->prepare("INSERT INTO carrier_audit (actor_id, action, access_kind, object_type, object_id, created_at) VALUES (NULL, 'k1.probe', 'write', 'k1_probe', ?, now())")->execute([$id]);
    $connection->prepare("INSERT INTO carrier_outbox (id, name, owner_module, actor_type, actor_id, payload, occurred_at, next_attempt_at, created_at, updated_at) VALUES (?::uuid, 'k1.probe', 'Journal', 'system', NULL, '{}'::jsonb, now(), now(), now(), now())")->execute([$id]);
};
$school->beginTransaction();
$school->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$low]);
$school->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$high]);
$school->prepare('INSERT INTO k1_probe (id, account_low, account_high, note) VALUES (?::uuid, ?::uuid, ?::uuid, ?)')->execute([$probe, $low, $high, 'rollback']);
$school->prepare("INSERT INTO carrier_audit (action, access_kind, object_type, object_id, created_at) VALUES ('k1.probe', 'write', 'k1_probe', ?, now())")->execute([$probe]);
$school->prepare("INSERT INTO carrier_outbox (id, name, owner_module, actor_type, payload, occurred_at, next_attempt_at, created_at, updated_at) VALUES (?::uuid, 'k1.probe', 'Journal', 'system', '{}'::jsonb, now(), now(), now(), now())")->execute([$probe]);
$school->rollBack();
$check($countOf($school, 'SELECT count(*) FROM k1_probe WHERE id = ?::uuid', [$probe]) === 0
    && $countOf($school, 'SELECT count(*) FROM carrier_audit WHERE object_id = ?', [$probe]) === 0
    && $countOf($school, 'SELECT count(*) FROM carrier_outbox WHERE id = ?::uuid', [$probe]) === 0, 'rollback removes the domain row together with carrier_audit and carrier_outbox');

$identity->beginTransaction();
$identity->prepare('SELECT id FROM users WHERE id = ?::uuid FOR UPDATE')->execute([$high]);
$timeoutState = '';
try {
    $write($school, $probe, $low, $high);
    $school->commit();
} catch (PDOException $error) {
    if ($school->inTransaction()) {
        $school->rollBack();
    }
    $timeoutState = $sqlState($error);
}
$rolled = $countOf($school, 'SELECT count(*) FROM k1_probe WHERE id = ?::uuid', [$probe]) === 0
    && $countOf($school, 'SELECT count(*) FROM carrier_audit WHERE object_id = ?', [$probe]) === 0
    && $countOf($school, 'SELECT count(*) FROM carrier_outbox WHERE id = ?::uuid', [$probe]) === 0;
$identity->commit();
$committed = false;
$commitError = '';
for ($attempt = 1; $attempt <= 3 && ! $committed; $attempt++) {
    try {
        $write($school, $probe, $low, $high);
        $school->commit();
        $committed = true;
    } catch (PDOException $error) {
        if ($school->inTransaction()) {
            $school->rollBack();
        }
        $commitError = $sqlState($error);
        if (! in_array($sqlState($error), ['55P03', '40P01'], true)) {
            break;
        }
    }
}
$check($timeoutState === '55P03' && $rolled && $committed && $countOf($school, 'SELECT count(*) FROM k1_probe WHERE id = ?::uuid', [$probe]) === 1, 'lock_timeout rolls the command back and a bounded retry commits once'.($committed ? '' : ' '.$commitError));

$school->prepare('UPDATE k1_probe SET note = ? WHERE id = ?::uuid')->execute(['historical', $probe]);
$identity->prepare('UPDATE users SET merged_into_id = ?::uuid, merged_at = now() WHERE id = ?::uuid')->execute([$high, $low]);
$school->prepare('UPDATE k1_probe SET note = ? WHERE id = ?::uuid')->execute(['still-historical', $probe]);
$aliasState = '';
$aliasMessage = '';
try {
    $school->prepare('UPDATE k1_probe SET account_high = ?::uuid WHERE id = ?::uuid')->execute([$low, $probe]);
} catch (PDOException $error) {
    $aliasState = $sqlState($error);
    $aliasMessage = $error->getMessage();
}
$newState = '';
try {
    $school->prepare('INSERT INTO k1_probe (id, account_low, account_high, note) VALUES (?::uuid, ?::uuid, ?::uuid, ?)')->execute(['11111111-1111-4111-8111-000000000011', $low, $high, 'alias']);
} catch (PDOException $error) {
    $newState = $sqlState($error);
}
$check($aliasState === '23514' && str_contains($aliasMessage, 'account alias forbidden') && $newState === '23514' && (string) $one($school, 'SELECT note FROM k1_probe WHERE id = ?::uuid', [$probe]) === 'still-historical', 'unchanged historical reference stays; a changed or new alias reference is rejected');

$sessionState = '';
try {
    $identity->prepare('UPDATE sessions SET last_activity = 2 WHERE id = ?')->execute(['k1-session']);
} catch (PDOException $error) {
    $sessionState = $sqlState($error);
}
$newSession = '';
$newSessionMessage = '';
try {
    $identity->prepare("INSERT INTO sessions (id, user_id, payload, last_activity) VALUES ('k1-session-new', ?::uuid, '', 3)")->execute([$low]);
} catch (PDOException $error) {
    $newSession = $sqlState($error);
    $newSessionMessage = $error->getMessage();
}
$check($sessionState === '' && $newSession === '23514' && str_contains($newSessionMessage, 'account alias forbidden'), 'a new session alias is rejected and an unchanged session update stays legal');

$raceLow = '00000000-0000-4000-8000-000000000021';
$raceHigh = 'ffffffff-ffff-4000-8000-000000000022';
$insertUser($identity, $raceLow, 'k1-race-low@example.test');
$insertUser($identity, $raceHigh, 'k1-race-high@example.test');
$race = k1Race($root, 'high-first', $raceLow, $raceHigh);
$check(in_array($race, ['40P01', '55P03'], true), 'opposite account order deadlocks or times out ('.$race.')');
$sorted = k1Race($root, 'sorted', $raceLow, $raceHigh);
$check($sorted === 'OK', 'sorted account order commits ('.$sorted.')');

// K2 reapplies school-owner grants in the same disposable database.
$admin->exec('DROP TABLE school.k1_probe');

$receiptOut = getenv('K1_RECEIPT_OUT');
if ($receiptOut !== false && $receiptOut !== '' && $failed === 0) {
    $directory = dirname($receiptOut);
    if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
        throw new RuntimeException("Cannot create receipt directory {$directory}");
    }
    $row = $admin->query(<<<'SQL'
        SELECT current_database() AS database, current_setting('server_version_num')::int AS server_version_num,
               coalesce(shobj_description(d.oid, 'pg_database'), '') AS comment,
               c.system_identifier::text AS system_identifier
        FROM pg_database d CROSS JOIN pg_control_system() c
        WHERE d.datname = current_database()
        SQL)->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new RuntimeException('Could not inspect the proof database');
    }
    $row['server_version_num'] = (int) $row['server_version_num'];
    $receipt = json_encode(['step' => 'k1-canonical-reference'] + $row + [
        'test_run_id' => getenv('TEST_RUN_ID'),
        'ok' => true,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($receiptOut, $receipt, LOCK_EX) !== strlen($receipt)) {
        throw new RuntimeException("Cannot write receipt {$receiptOut}");
    }
}

echo "k1-canonical-reference: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

function quoteIdent(string $name): string
{
    return '"'.str_replace('"', '""', $name).'"';
}

function k1Worker(string $first, string $second): int
{
    $host = getenv('EDUFY_DB_HOST') ?: '';
    $port = getenv('EDUFY_DB_PORT') ?: '5432';
    $database = getenv('EDUFY_DB_DATABASE') ?: '';
    $password = getenv('EDUFY_DB_PASSWORD_SCHOOL_RUNTIME') ?: '';
    $connection = new PDO("pgsql:host={$host};port={$port};dbname={$database}", 'school_runtime', $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $connection->beginTransaction();
    try {
        $connection->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$first]);
        fwrite(STDOUT, "READY\n");
        fflush(STDOUT);
        $connection->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$second]);
        $connection->commit();
        fwrite(STDOUT, "OK\n");
    } catch (PDOException $error) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        fwrite(STDOUT, 'ERR '.($error->errorInfo[0] ?? '')."\n");
    }

    return 0;
}

function k1Race(string $root, string $mode, string $low, string $high): string
{
    $host = getenv('EDUFY_DB_HOST') ?: '';
    $port = getenv('EDUFY_DB_PORT') ?: '5432';
    $database = getenv('EDUFY_DB_DATABASE') ?: '';
    $password = getenv('EDUFY_DB_PASSWORD_SCHOOL_RUNTIME') ?: '';
    $parentUser = $mode === 'sorted' ? 'school_runtime' : 'identity_runtime';
    $parentPassword = $mode === 'sorted' ? $password : (getenv('EDUFY_DB_PASSWORD_IDENTITY_RUNTIME') ?: '');
    $parent = new PDO("pgsql:host={$host};port={$port};dbname={$database}", $parentUser, $parentPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $parent->beginTransaction();
    try {
        if ($mode !== 'sorted') {
            // Merge locks FOR UPDATE. Share locks do not conflict with each other.
            $parent->prepare('SELECT id FROM identity.users WHERE id = ?::uuid FOR UPDATE')->execute([$low]);
        }
    } catch (PDOException $error) {
        if ($parent->inTransaction()) {
            $parent->rollBack();
        }

        return 'PRELOCK '.($error->errorInfo[0] ?? '').' '.$error->getMessage();
    }
    $first = $mode === 'sorted' ? $low : $high;
    $second = $mode === 'sorted' ? $high : $low;
    $command = [PHP_BINARY, $root.'/tools/tests/k1-canonical-reference.php', 'worker', $first, $second];
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        $parent->rollBack();

        return 'NO-PROC';
    }
    stream_set_blocking($pipes[1], false);
    $ready = false;
    $buffer = '';
    $started = microtime(true);
    while (microtime(true) - $started < 8) {
        $chunk = fread($pipes[1], 256);
        if (is_string($chunk) && $chunk !== '') {
            $buffer .= $chunk;
        }
        if (str_contains($buffer, 'READY')) {
            $ready = true;
            break;
        }
        usleep(50000);
    }
    if (! $ready) {
        if ($parent->inTransaction()) {
            $parent->rollBack();
        }
        proc_terminate($process);
        proc_close($process);

        return 'NO-READY '.$buffer;
    }
    $parentState = 'OK';
    try {
        if ($mode === 'sorted') {
            $parent->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$low]);
            $parent->prepare('SELECT identity.assert_canonical_reference_v1(?::uuid)')->execute([$high]);
        } else {
            $parent->prepare('SELECT id FROM identity.users WHERE id = ?::uuid FOR UPDATE')->execute([$high]);
        }
        $parent->commit();
    } catch (PDOException $error) {
        if ($parent->inTransaction()) {
            $parent->rollBack();
        }
        $parentState = (string) ($error->errorInfo[0] ?? '');
    }
    stream_set_blocking($pipes[1], true);
    $rest = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $child = trim($buffer.$rest);
    if ($mode === 'sorted') {
        return str_contains($child, 'OK') && $parentState === 'OK' ? 'OK' : 'parent='.$parentState.' child='.$child.' '.$err;
    }
    foreach (['40P01', '55P03'] as $state) {
        if ($parentState === $state || str_contains($child, $state)) {
            return $state;
        }
    }

    return 'parent='.$parentState.' child='.$child.' '.$err;
}
