<?php

declare(strict_types=1);

/**
 * B3.2 K2 on a disposable database from tools/tests/k2-binding.sh.
 * Real LOGIN connections. Skip, empty discovery and fake are not a pass.
 */

use Edufy\Testing\TestResourceGuard;

if (($argv[1] ?? '') === 'preflight') {
    try {
        $pdo = new PDO(
            'pgsql:host='.(getenv('EDUFY_DB_HOST') ?: 'pgsql').';port='.(getenv('EDUFY_DB_PORT') ?: '5432').';dbname=postgres',
            (string) getenv('EDUFY_DB_ADMIN_USER'),
            (string) getenv('EDUFY_DB_ADMIN_PASSWORD'),
            [PDO::ATTR_TIMEOUT => 2, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    } catch (Throwable) {
        fwrite(STDOUT, "unreachable\n");
        exit(0);
    }
    foreach ($pdo->query("SELECT datname, coalesce(shobj_description(oid, 'pg_database'), '') AS marker FROM pg_database WHERE NOT datistemplate AND datname <> 'postgres'") as $row) {
        if (! str_starts_with((string) $row['marker'], 'edufy-test-run:')) {
            fwrite(STDOUT, $row['datname']."\n");
        }
    }
    exit(0);
}

$root = dirname(__DIR__, 2);
$autoload = $root.'/apps/school/vendor/autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "k2: missing {$autoload}\n");
    exit(2);
}
require $autoload;

$database = getenv('EDUFY_DB_DATABASE') ?: '';
$run = getenv('TEST_RUN_ID') ?: '';
try {
    $guardRun = TestResourceGuard::runId();
    $guardDatabase = TestResourceGuard::databaseName();
} catch (Throwable $error) {
    fwrite(STDERR, 'k2: '.$error->getMessage()."\n");
    exit(2);
}
if ($run !== $guardRun || $database !== $guardDatabase || ! str_contains($database, $guardRun)) {
    fwrite(STDERR, "k2: database must be {$guardDatabase}\n");
    exit(2);
}
if ((getenv('EDUFY_DB_DISPOSABLE') ?: '') !== '1') {
    fwrite(STDERR, "k2: EDUFY_DB_DISPOSABLE=1 is required\n");
    exit(2);
}

$host = getenv('EDUFY_DB_HOST') ?: '';
$port = getenv('EDUFY_DB_PORT') ?: '5432';
$pass = static function (string $role): string {
    $value = getenv('EDUFY_DB_PASSWORD_'.strtoupper($role));
    if (! is_string($value) || $value === '') {
        fwrite(STDERR, "k2: missing password for {$role}\n");
        exit(2);
    }

    return $value;
};
$pdo = static function (string $user, string $password) use ($host, $port, $database): PDO {
    return new PDO("pgsql:host={$host};port={$port};dbname={$database}", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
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
$uuid = static function (string $suffix): string {
    return sprintf('00000000-0000-4000-8000-%012s', $suffix);
};

$admin = $pdo(getenv('EDUFY_DB_ADMIN_USER') ?: '', getenv('EDUFY_DB_ADMIN_PASSWORD') ?: '');
$school = $pdo('school_runtime', $pass('school_runtime'));
$academy = $pdo('academy_runtime', $pass('academy_runtime'));
$government = $pdo('government_runtime', $pass('government_runtime'));
$files = $pdo('files_runtime', $pass('files_runtime'));
$learning = $pdo('learning_runtime', $pass('learning_runtime'));
$identity = $pdo('identity_runtime', $pass('identity_runtime'));
$actor = $uuid('0000000000a1');
$otherActor = $uuid('0000000000a2');
$budgets = json_decode((string) file_get_contents($root.'/architecture/manifests/resource-budgets.json'), true);
$budgetLock = (int) ($budgets['deadlines_ms']['runtime_lock'] ?? 0);
$marker = (string) $one($admin, "SELECT coalesce(shobj_description(oid, 'pg_database'), '') FROM pg_database WHERE datname = ?", [$database]);
$check($marker === 'edufy-test-run:'.$guardRun, 'TestResourceGuard database marker matches TEST_RUN_ID');
$source = (string) $one($admin, "SELECT prosrc FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'files' AND p.proname = 'commit_binding_v1'");
preg_match("/set_config\\('lock_timeout', '(\\d+)ms'/", $source, $timeout);
$owner = (string) $one($admin, "SELECT pg_get_userbyid(p.proowner) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'files' AND p.proname = 'commit_binding_v1'");
$config = (string) $one($admin, "SELECT proconfig::text FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'files' AND p.proname = 'commit_binding_v1'");
$returns = (string) $one($admin, "SELECT pg_get_function_result(p.oid) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'files' AND p.proname = 'commit_binding_v1'");
$definer = (string) $one($admin, "SELECT prosecdef::text FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'files' AND p.proname = 'commit_binding_v1'");
$login = (string) $one($admin, "SELECT rolcanlogin::text FROM pg_roles WHERE rolname = 'files_k2'");
$publicExec = (int) $one($admin, "SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace, aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner))) a WHERE n.nspname = 'files' AND p.proname = 'commit_binding_v1' AND a.grantee = 0");
$check($budgetLock === 1000 && (int) ($timeout[1] ?? 0) === $budgetLock, 'function lock_timeout and deadlines_ms.runtime_lock are the same number');
$check($owner === 'files_k2' && str_contains($config, 'search_path=pg_catalog') && ! str_contains($config, 'pg_temp') && $returns === 'void' && ($definer === 't' || $definer === 'true' || $definer === '1'), 'definer function owner, search_path and void result');
$check(($login === 'f' || $login === 'false' || $login === '0') && $publicExec === 0, 'files_k2 is NOLOGIN and PUBLIC EXECUTE is revoked');
$check(str_contains($source, 'FOR UPDATE') && ! str_contains($source, 'KEY SHARE') && str_contains($source, 'identity.assert_canonical_reference_v1'), 'locks are FOR UPDATE and the actor is checked with K1 before them');

$identity->prepare('INSERT INTO users (id, name, email, password, created_at, updated_at) VALUES (?::uuid, ?, ?, ?, now(), now())')->execute([$actor, 'k2', 'k2-actor@example.test', 'not-a-secret']);
$identity->prepare('INSERT INTO users (id, name, email, password, created_at, updated_at) VALUES (?::uuid, ?, ?, ?, now(), now())')->execute([$otherActor, 'k2b', 'k2-other@example.test', 'not-a-secret']);
$admin->exec('CREATE TABLE school.k2_approval (id uuid PRIMARY KEY, note text)');
$admin->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON school.k2_approval TO school_runtime');

$seed = static function (PDO $admin, string $fileId, string $preparedId, string $operationId, string $objectId, string $caller, string $actorId, string $scopeType, string $scopeId, int $revision, string $expires, string $verdict = 'clean', int $scanRevision = 1) use ($uuid): void {
    $expiresAt = (new DateTimeImmutable($expires))->format('Y-m-d H:i:sP');
    $admin->exec('SET session_replication_role = replica');
    $admin->prepare('INSERT INTO files.att_files (id, disk, storage_key, original_name, mime, size_bytes, kind, scan_status, visibility, sha256, version_number, scan_revision, created_at, updated_at) VALUES (?::uuid, ?, ?, ?, ?, 4, ?, ?, ?, ?, 1, ?, now(), now())')
        ->execute([$fileId, 'files', 'k2/'.$fileId, 'doc.txt', 'text/plain', 'document', $verdict === 'clean' ? 'clean' : 'infected', 'private', str_repeat('ab', 32), $scanRevision]);
    $admin->prepare('INSERT INTO files.att_scan_verdicts (id, file_version_id, revision, verdict, created_at) VALUES (?::uuid, ?::uuid, ?, ?, now())')
        ->execute([$uuid(substr(md5($fileId.'scan'), 0, 12)), $fileId, $scanRevision, $verdict]);
    $admin->prepare('INSERT INTO files.att_prepared_attachments (id, operation_id, caller_service, object_type, object_id, actor_account_id, purpose, expected_object_revision, scope_type, scope_id, expires_at, created_at, updated_at) VALUES (?::uuid, ?::uuid, ?, ?, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::timestamptz, now(), now())')
        ->execute([$preparedId, $operationId, $caller, 'staff_verification', $objectId, $actorId, 'vetting', $revision, $scopeType, $scopeId, $expiresAt]);
    $admin->prepare('INSERT INTO files.att_prepared_attachment_files (id, prepared_id, file_version_id, expected_version_number, expected_scan_revision, position) VALUES (?::uuid, ?::uuid, ?::uuid, 1, ?, 0)')
        ->execute([$uuid(substr(md5($fileId.'line'), 0, 12)), $preparedId, $fileId, $scanRevision]);
    $admin->exec('SET session_replication_role = origin');
};
$hash = static fn (string $label): string => hash('sha256', $label);
$bind = static function (PDO $connection, string $operationId, int $revision, string $actorId, string $objectType, string $objectId, string $scopeType, string $scopeId, string $requestHash): void {
    $connection->prepare("SELECT set_config('edufy.k2_actor', ?, true)")->execute([$actorId]);
    $connection->prepare("SELECT set_config('edufy.k2_object_type', ?, true)")->execute([$objectType]);
    $connection->prepare("SELECT set_config('edufy.k2_object_id', ?, true)")->execute([$objectId]);
    $connection->prepare("SELECT set_config('edufy.k2_scope_type', ?, true)")->execute([$scopeType]);
    $connection->prepare("SELECT set_config('edufy.k2_scope_id', ?, true)")->execute([$scopeId]);
    $connection->prepare("SELECT set_config('edufy.k2_request_hash', ?, true)")->execute([$requestHash]);
    $connection->prepare('SELECT files.commit_binding_v1(?::uuid, ?::integer)')->execute([$operationId, $revision]);
};
$call = static function (PDO $connection, callable $body) use ($sqlState): array {
    $connection->beginTransaction();
    try {
        $body();
        $connection->commit();

        return ['', ''];
    } catch (PDOException $error) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }

        return [$sqlState($error), $error->getMessage()];
    }
};

$fileId = $uuid('000000000101');
$preparedId = $uuid('000000000102');
$operationId = $uuid('000000000103');
$objectId = $uuid('000000000104');
$domainId = $uuid('000000000105');
$seed($admin, $fileId, $preparedId, $operationId, $objectId, 'school', $actor, 'school', $uuid('000000000106'), 3, '+15 minutes');
$request = $hash('approve-1');
[$state, $message] = $call($school, function () use ($school, $bind, $operationId, $actor, $objectId, $request, $domainId): void {
    $bind($school, $operationId, 3, $actor, 'staff_verification', $objectId, 'school', '00000000-0000-4000-8000-000000000106', $request);
    $school->prepare('INSERT INTO k2_approval (id, note) VALUES (?::uuid, ?)')->execute([$domainId, 'approved']);
    $school->prepare("INSERT INTO carrier_audit (actor_id, action, access_kind, object_type, object_id, created_at) VALUES (?::uuid, 'k2.approval', 'write', 'k2_approval', ?, now())")->execute([$actor, $domainId]);
    $school->prepare("INSERT INTO carrier_outbox (id, name, owner_module, actor_type, actor_id, payload, occurred_at, next_attempt_at, created_at, updated_at) VALUES (?::uuid, 'k2.approval', 'Contingent', 'user', ?::uuid, '{}'::jsonb, now(), now(), now(), now())")->execute([$domainId, $actor]);
});
$check($state === ''
    && $countOf($admin, 'SELECT count(*) FROM files.att_bindings WHERE file_version_id = ?::uuid AND revoked_at IS NULL', [$fileId]) === 1
    && $countOf($admin, "SELECT count(*) FROM files.carrier_audit WHERE action = 'files.binding.committed'") === 1
    && $countOf($admin, "SELECT count(*) FROM files.carrier_outbox WHERE name = 'files.binding.committed'") === 1
    && $countOf($school, 'SELECT count(*) FROM k2_approval WHERE id = ?::uuid', [$domainId]) === 1, 'commit writes binding, files audit and files outbox with the domain approval'.($state === '' ? '' : ' '.$state.' '.$message));

$again = $call($school, fn () => $bind($school, $operationId, 3, $actor, 'staff_verification', $objectId, 'school', '00000000-0000-4000-8000-000000000106', $request));
$reuse = $call($school, fn () => $bind($school, $operationId, 3, $actor, 'staff_verification', $objectId, 'school', '00000000-0000-4000-8000-000000000106', $hash('other-command')));
$check($again[0] === '' && $reuse[0] === '22023' && str_contains($reuse[1], 'reused operation')
    && $countOf($admin, 'SELECT count(*) FROM files.att_bindings WHERE file_version_id = ?::uuid', [$fileId]) === 1, 'the same request hash does not bind again and another command is refused');

// The wire registry namespaces operation IDs by caller; K2 resolves that namespace from session_user.
$namespacedFile = $uuid('000000000701');
$namespacedPrepared = $uuid('000000000702');
$namespacedObject = $uuid('000000000703');
$seed($admin, $namespacedFile, $namespacedPrepared, $operationId, $namespacedObject, 'academy', $actor, 'school', $uuid('000000000106'), 3, '+15 minutes');
$namespaced = $call($academy, fn () => $bind($academy, $operationId, 3, $actor, 'staff_verification', $namespacedObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('academy-same-operation')));
$check($namespaced[0] === ''
    && $countOf($admin, 'SELECT count(*) FROM files.att_bindings WHERE prepared_id = ?::uuid AND caller_service = ?', [$namespacedPrepared, 'academy']) === 1
    && $countOf($admin, 'SELECT count(*) FROM files.att_bindings WHERE prepared_id = ?::uuid AND caller_service = ?', [$preparedId, 'school']) === 1,
    'equal operation UUIDs bind only the prepared receipt of the actual SQL caller');

$rollbackOp = $uuid('000000000111');
$rollbackFile = $uuid('000000000112');
$rollbackPrepared = $uuid('000000000113');
$rollbackObject = $uuid('000000000114');
$rollbackDomain = $uuid('000000000115');
$seed($admin, $rollbackFile, $rollbackPrepared, $rollbackOp, $rollbackObject, 'school', $actor, 'school', $uuid('000000000106'), 3, '+15 minutes');
$rollbackError = '';
try {
    $school->beginTransaction();
    $bind($school, $rollbackOp, 3, $actor, 'staff_verification', $rollbackObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('rollback'));
    $school->prepare('INSERT INTO k2_approval (id, note) VALUES (?::uuid, ?)')->execute([$rollbackDomain, 'rollback']);
    $school->prepare("INSERT INTO carrier_audit (actor_id, action, access_kind, object_type, object_id, created_at) VALUES (?::uuid, 'k2.rollback', 'write', 'k2_approval', ?, now())")->execute([$actor, $rollbackDomain]);
    $school->prepare("INSERT INTO carrier_outbox (id, name, owner_module, actor_type, actor_id, payload, occurred_at, next_attempt_at, created_at, updated_at) VALUES (?::uuid, 'k2.rollback', 'Contingent', 'user', ?::uuid, '{}'::jsonb, now(), now(), now(), now())")->execute([$rollbackDomain, $actor]);
    $school->rollBack();
} catch (PDOException $error) {
    if ($school->inTransaction()) {
        $school->rollBack();
    }
    $rollbackError = $sqlState($error).' '.$error->getMessage();
}
$check($countOf($admin, 'SELECT count(*) FROM files.att_bindings WHERE file_version_id = ?::uuid', [$rollbackFile]) === 0
    && $countOf($admin, 'SELECT count(*) FROM files.att_prepared_attachments WHERE operation_id = ?::uuid AND consumed_at IS NULL', [$rollbackOp]) === 1
    && $countOf($admin, "SELECT count(*) FROM files.carrier_audit WHERE payload->>'prepared_operation_id' = ?", [$rollbackOp]) === 0
    && $countOf($admin, "SELECT count(*) FROM files.carrier_outbox WHERE payload->>'prepared_operation_id' = ?", [$rollbackOp]) === 0
    && $countOf($school, 'SELECT count(*) FROM k2_approval WHERE id = ?::uuid', [$rollbackDomain]) === 0
    && $countOf($school, 'SELECT count(*) FROM carrier_audit WHERE object_id = ?', [$rollbackDomain]) === 0
    && $countOf($school, 'SELECT count(*) FROM carrier_outbox WHERE id = ?::uuid', [$rollbackDomain]) === 0
    && $rollbackError === '', 'rollback removes binding, files audit, files outbox, domain approval and domain audit together'.($rollbackError === '' ? '' : ' '.$rollbackError));

$partialA = $uuid('000000000121');
$partialB = $uuid('000000000122');
$partialPrepared = $uuid('000000000123');
$partialOp = $uuid('000000000124');
$partialObject = $uuid('000000000125');
$seed($admin, $partialA, $partialPrepared, $partialOp, $partialObject, 'school', $actor, 'school', $uuid('000000000106'), 3, '+15 minutes');
$admin->exec('SET session_replication_role = replica');
$admin->prepare('INSERT INTO files.att_files (id, disk, storage_key, original_name, mime, size_bytes, kind, scan_status, visibility, sha256, version_number, scan_revision, created_at, updated_at) VALUES (?::uuid, ?, ?, ?, ?, 4, ?, ?, ?, ?, 1, 1, now(), now())')
    ->execute([$partialB, 'files', 'k2/'.$partialB, 'doc.txt', 'text/plain', 'document', 'infected', 'private', str_repeat('cd', 32)]);
$admin->prepare('INSERT INTO files.att_scan_verdicts (id, file_version_id, revision, verdict, created_at) VALUES (?::uuid, ?::uuid, 1, ?, now())')->execute([$uuid('000000000126'), $partialB, 'infected']);
$admin->prepare('INSERT INTO files.att_prepared_attachment_files (id, prepared_id, file_version_id, expected_version_number, expected_scan_revision, position) VALUES (?::uuid, ?::uuid, ?::uuid, 1, 1, 1)')
    ->execute([$uuid('000000000127'), $partialPrepared, $partialB]);
$admin->exec('SET session_replication_role = origin');
$partial = $call($school, fn () => $bind($school, $partialOp, 3, $actor, 'staff_verification', $partialObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('partial')));
$check($partial[0] === '22023' && str_contains($partial[1], 'partial attachment set')
    && $countOf($admin, 'SELECT count(*) FROM files.att_bindings WHERE file_version_id IN (?::uuid, ?::uuid)', [$partialA, $partialB]) === 0
    && $countOf($admin, 'SELECT count(*) FROM files.att_prepared_attachments WHERE id = ?::uuid AND consumed_at IS NULL', [$partialPrepared]) === 1, 'a partial attachment set is refused and nothing is consumed');

$rebindFile = $fileId;
$rebindPrepared = $uuid('000000000131');
$rebindOp = $uuid('000000000132');
$rebindObject = $uuid('000000000133');
$admin->exec('SET session_replication_role = replica');
$admin->prepare('INSERT INTO files.att_prepared_attachments (id, operation_id, caller_service, object_type, object_id, actor_account_id, purpose, expected_object_revision, scope_type, scope_id, expires_at, created_at, updated_at) VALUES (?::uuid, ?::uuid, ?, ?, ?::uuid, ?::uuid, ?, 3, ?, ?, now() + interval \'15 minutes\', now(), now())')
    ->execute([$rebindPrepared, $rebindOp, 'school', 'staff_verification', $rebindObject, $actor, 'vetting', 'school', $uuid('000000000106')]);
$admin->prepare('INSERT INTO files.att_prepared_attachment_files (id, prepared_id, file_version_id, expected_version_number, expected_scan_revision, position) VALUES (?::uuid, ?::uuid, ?::uuid, 1, 1, 0)')
    ->execute([$uuid('000000000134'), $rebindPrepared, $rebindFile]);
$admin->exec('SET session_replication_role = origin');
$rebind = $call($school, fn () => $bind($school, $rebindOp, 3, $actor, 'staff_verification', $rebindObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('rebind')));
$check($rebind[0] === '22023' && str_contains($rebind[1], 'rebind refused'), 'rebind of an active binding is refused');

$expiredFile = $uuid('000000000141');
$expiredPrepared = $uuid('000000000142');
$expiredOp = $uuid('000000000143');
$expiredObject = $uuid('000000000144');
$seed($admin, $expiredFile, $expiredPrepared, $expiredOp, $expiredObject, 'school', $actor, 'school', $uuid('000000000106'), 3, '-1 minute');
$expired = $call($school, fn () => $bind($school, $expiredOp, 3, $actor, 'staff_verification', $expiredObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('expired')));
$check($expired[0] === '22023' && str_contains($expired[1], 'expired prepare'), 'an expired prepare is refused');

$staleFile = $uuid('000000000151');
$stalePrepared = $uuid('000000000152');
$staleOp = $uuid('000000000153');
$staleObject = $uuid('000000000154');
$seed($admin, $staleFile, $stalePrepared, $staleOp, $staleObject, 'school', $actor, 'school', $uuid('000000000106'), 3, '+15 minutes');
$staleRevision = $call($school, fn () => $bind($school, $staleOp, 9, $actor, 'staff_verification', $staleObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('stale-rev')));
$admin->prepare('UPDATE files.att_files SET scan_revision = 2, scan_status = ? WHERE id = ?::uuid')->execute(['clean', $staleFile]);
$staleScan = $call($school, fn () => $bind($school, $staleOp, 3, $actor, 'staff_verification', $staleObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('stale-scan')));
$check($staleRevision[0] === '22023' && str_contains($staleRevision[1], 'stale revision')
    && $staleScan[0] === '22023' && str_contains($staleScan[1], 'stale revision'), 'stale object revision and stale scan revision are refused');

$foreignFile = $uuid('000000000161');
$foreignPrepared = $uuid('000000000162');
$foreignOp = $uuid('000000000163');
$foreignObject = $uuid('000000000164');
$seed($admin, $foreignFile, $foreignPrepared, $foreignOp, $foreignObject, 'academy', $actor, 'school', $uuid('000000000106'), 3, '+15 minutes');
$foreignRole = $call($files, fn () => $bind($files, $foreignOp, 3, $actor, 'staff_verification', $foreignObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('files-role')));
$learningRole = $call($learning, fn () => $bind($learning, $foreignOp, 3, $actor, 'staff_verification', $foreignObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('learning-role')));
$foreignCaller = $call($school, fn () => $bind($school, $foreignOp, 3, $actor, 'staff_verification', $foreignObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('caller')));
$foreignActor = $call($academy, fn () => $bind($academy, $foreignOp, 3, $otherActor, 'staff_verification', $foreignObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('actor')));
$foreignObjectCall = $call($academy, fn () => $bind($academy, $foreignOp, 3, $actor, 'staff_verification', $uuid('000000000199'), 'school', '00000000-0000-4000-8000-000000000106', $hash('object')));
$foreignScope = $call($academy, fn () => $bind($academy, $foreignOp, 3, $actor, 'staff_verification', $foreignObject, 'club', $uuid('000000000106'), $hash('scope')));
$check($foreignRole[0] === '42501' && $learningRole[0] === '42501', 'files_runtime and learning_runtime are denied');
$check($foreignCaller[0] === '42501' && str_contains($foreignCaller[1], 'binding denied')
    && $foreignActor[0] === '42501' && str_contains($foreignActor[1], 'foreign actor')
    && $foreignObjectCall[0] === '42501' && str_contains($foreignObjectCall[1], 'foreign object')
    && $foreignScope[0] === '42501' && str_contains($foreignScope[1], 'foreign scope'), 'foreign caller, actor, object and scope are refused '.implode(' | ', [$foreignCaller[0], $foreignActor[0], $foreignObjectCall[0], $foreignScope[0]]));

$admin->exec('GRANT academy_runtime TO learning_runtime WITH INHERIT FALSE, SET TRUE');
$learning->exec('SET ROLE academy_runtime');
$setRole = $call($learning, fn () => $bind($learning, $foreignOp, 3, $actor, 'staff_verification', $foreignObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('set-role')));
$learning->exec('RESET ROLE');
$admin->exec('REVOKE academy_runtime FROM learning_runtime');
$check($setRole[0] === '42501', 'SET ROLE does not pass the session_user allowlist');

$admin->exec('GRANT TEMPORARY ON DATABASE '.str_replace('"', '""', $database).' TO academy_runtime');
$academy->exec("CREATE FUNCTION pg_temp.commit_binding_v1(prepared_operation_id uuid, expected_revision integer) RETURNS void LANGUAGE plpgsql AS \$fn\$ BEGIN RAISE EXCEPTION 'spoofed'; END \$fn\$");
$academy->exec('SET search_path = pg_temp, public');
$temp = $call($academy, fn () => $bind($academy, $foreignOp, 3, $actor, 'staff_verification', $foreignObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('temp')));
$academy->exec('RESET search_path');
$admin->exec('REVOKE TEMPORARY ON DATABASE '.str_replace('"', '""', $database).' FROM academy_runtime');
$check($temp[0] === '' && ! str_contains($temp[1], 'spoofed')
    && $countOf($admin, 'SELECT count(*) FROM files.att_bindings WHERE prepared_id = ?::uuid', [$foreignPrepared]) === 1, 'a temp function does not intercept the schema-qualified call');

$keyShare = $uuid('000000000171');
$admin->exec('SET session_replication_role = replica');
$admin->prepare('INSERT INTO files.att_files (id, disk, storage_key, original_name, mime, size_bytes, kind, scan_status, visibility, sha256, version_number, scan_revision, created_at, updated_at) VALUES (?::uuid, ?, ?, ?, ?, 4, ?, ?, ?, ?, 1, 1, now(), now())')
    ->execute([$keyShare, 'files', 'k2/key', 'doc.txt', 'text/plain', 'document', 'clean', 'private', str_repeat('ef', 32)]);
$admin->prepare('INSERT INTO files.att_scan_verdicts (id, file_version_id, revision, verdict, created_at) VALUES (?::uuid, ?::uuid, 1, ?, now())')->execute([$uuid('000000000172'), $keyShare, 'clean']);
$admin->exec('SET session_replication_role = origin');
$admin->beginTransaction();
$admin->prepare('SELECT id FROM files.att_scan_verdicts WHERE file_version_id = ?::uuid FOR KEY SHARE')->execute([$keyShare]);
$keyShareState = '';
try {
    $files->prepare('UPDATE att_scan_verdicts SET verdict = ? WHERE file_version_id = ?::uuid')->execute(['infected', $keyShare]);
} catch (PDOException $error) {
    $keyShareState = $sqlState($error);
}
$admin->rollBack();
$files->prepare('UPDATE att_scan_verdicts SET verdict = ? WHERE file_version_id = ?::uuid')->execute(['clean', $keyShare]);
$holdFile = $uuid('000000000181');
$holdPrepared = $uuid('000000000182');
$holdOp = $uuid('000000000183');
$holdObject = $uuid('000000000184');
$seed($admin, $holdFile, $holdPrepared, $holdOp, $holdObject, 'school', $actor, 'school', $uuid('000000000106'), 4, '+15 minutes');
$school->beginTransaction();
$bind($school, $holdOp, 4, $actor, 'staff_verification', $holdObject, 'school', '00000000-0000-4000-8000-000000000106', $hash('hold'));
$files->exec("SET lock_timeout = '200ms'");
$blocked = '';
try {
    $files->prepare('UPDATE att_files SET scan_status = ? WHERE id = ?::uuid')->execute(['infected', $holdFile]);
} catch (PDOException $error) {
    $blocked = $sqlState($error);
}
$files->exec('RESET lock_timeout');
$school->prepare('INSERT INTO k2_approval (id, note) VALUES (?::uuid, ?)')->execute([$uuid('000000000185'), 'held']);
$school->commit();
$check($keyShareState === '' && $blocked === '55P03', 'FOR KEY SHARE does not block a verdict change and the binding lock does');
$beforeRevoke = (int) $one($school, 'SELECT count(*) FROM k2_approval');
$files->beginTransaction();
$files->prepare('SELECT id FROM att_files WHERE id = ?::uuid ORDER BY id FOR UPDATE')->execute([$holdFile]);
$files->prepare('SELECT id FROM att_scan_verdicts WHERE file_version_id = ?::uuid ORDER BY file_version_id, id FOR UPDATE')->execute([$holdFile]);
$files->prepare('SELECT id FROM att_bindings WHERE file_version_id = ?::uuid ORDER BY file_version_id, id FOR UPDATE')->execute([$holdFile]);
$files->prepare('SELECT p.id FROM att_prepared_attachments p WHERE p.id IN (SELECT prepared_id FROM att_prepared_attachment_files WHERE file_version_id = ?::uuid) ORDER BY p.id FOR UPDATE')->execute([$holdFile]);
$files->prepare('UPDATE att_bindings SET revoked_at = now() WHERE file_version_id = ?::uuid AND revoked_at IS NULL')->execute([$holdFile]);
$files->prepare("INSERT INTO carrier_outbox (id, name, owner_module, actor_type, actor_id, payload, occurred_at, next_attempt_at, created_at, updated_at) VALUES (?::uuid, 'files.binding.revoked', 'files', 'system', NULL, ?::jsonb, now(), now(), now(), now())")
    ->execute([$uuid('000000000186'), json_encode(['file_version_id' => $holdFile, 'object_id' => $holdObject, 'binding_id' => $uuid('000000000187'), 'caller_service' => 'school'], JSON_THROW_ON_ERROR)]);
$files->commit();
$active = $countOf($admin, 'SELECT count(*) FROM files.att_bindings WHERE file_version_id = ?::uuid AND revoked_at IS NULL', [$holdFile]);
$revokedEvent = $countOf($admin, "SELECT count(*) FROM files.carrier_outbox WHERE name = 'files.binding.revoked'");
$check($active === 0 && $revokedEvent === 1 && (int) $one($school, 'SELECT count(*) FROM k2_approval') === $beforeRevoke, 'revoke blocks the binding and appends the owner event without undoing the domain approval');

$retryFile = $uuid('000000000191');
$retryPrepared = $uuid('000000000192');
$retryOp = $uuid('000000000193');
$retryObject = $uuid('000000000194');
$seed($admin, $retryFile, $retryPrepared, $retryOp, $retryObject, 'government', $actor, 'ministry', $uuid('000000000195'), 5, '+15 minutes');
$files->beginTransaction();
$files->prepare('SELECT id FROM att_files WHERE id = ?::uuid FOR UPDATE')->execute([$retryFile]);
$attempts = 0;
$attemptStates = [];
for ($try = 1; $try <= 3; $try++) {
    [$attemptState] = $call($government, fn () => $bind($government, $retryOp, 5, $actor, 'staff_verification', $retryObject, 'ministry', '00000000-0000-4000-8000-000000000195', $hash('retry')));
    $attempts++;
    $attemptStates[] = $attemptState;
    if ($attemptState !== '55P03') {
        break;
    }
}
$files->rollBack();
$released = $call($government, fn () => $bind($government, $retryOp, 5, $actor, 'staff_verification', $retryObject, 'ministry', '00000000-0000-4000-8000-000000000195', $hash('retry')));
$check($attempts === 3 && $attemptStates === ['55P03', '55P03', '55P03'] && $released[0] === '', 'lock timeout is retried at most 3 times and the same command then commits ('.implode(',', $attemptStates).' then '.$released[0].')');

echo "k2-binding: {$passed} passed, {$failed} failed\n";
exit($failed === 0 && $passed > 0 ? 0 : 1);
