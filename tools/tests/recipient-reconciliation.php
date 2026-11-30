<?php

declare(strict_types=1);

/** Focused real-LOGIN proof, with no Laravel boot, owner migrations or historical backfill. */
$run = getenv('TEST_RUN_ID') ?: '';
$database = getenv('EDUFY_DB_DATABASE');
if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $run) !== 1
    || $database !== 'edufy_recipients_'.$run) {
    throw new RuntimeException('Recipient reconciliation requires its run-owned disposable database.');
}
$connect = static fn (string $user, string $password): PDO => new PDO(
    'pgsql:host='.getenv('EDUFY_DB_HOST').';port='.(getenv('EDUFY_DB_PORT') ?: '5432').';dbname='.$database,
    $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$login = static fn (string $role): PDO => $connect($role, (string) getenv('EDUFY_DB_PASSWORD_'.strtoupper($role)));
$admin = $connect((string) getenv('EDUFY_DB_ADMIN_USER'), (string) getenv('EDUFY_DB_ADMIN_PASSWORD'));
$school = $login('school_runtime');
$government = $login('government_runtime');
$passed = 0;
$check = static function (bool $ok, string $description) use (&$passed): void {
    if (! $ok) {
        throw new RuntimeException($description);
    }
    $passed++;
    echo 'PASS '.$description.PHP_EOL;
};
$refuse = static function (Closure $operation, string $state, string $description) use ($check): void {
    try {
        $operation();
    } catch (PDOException $error) {
        $check(($error->errorInfo[0] ?? null) === $state, $description.' ('.$state.')');

        return;
    }
    throw new RuntimeException('Accepted forbidden operation: '.$description);
};
$operator = static function (string $service) use ($login): PDO {
    $db = $login($service.'_maintenance');
    $db->exec('SET ROLE NONE');

    return $db;
};
$reconcile = static function (PDO $db, string $producer, string $name, ?string $keys, ?bool $apply = false, int $version = 1): array {
    $query = $db->prepare('SELECT integration.reconcilerecipients(?, ?, ?::integer, ?::text[], ?::boolean)');
    $query->execute([$producer, $name, $version, $keys, $apply === null ? null : ($apply ? 'true' : 'false')]);

    return json_decode($query->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
};
$command = static function (array $args, ?string $service = null): array {
    $env = getenv();
    if ($service !== null) {
        // An operator needs only its own maintenance password, never admin or another service's secrets.
        foreach (array_keys($env) as $key) {
            if ((str_starts_with($key, 'EDUFY_DB_PASSWORD_') && $key !== 'EDUFY_DB_PASSWORD_'.strtoupper($service).'_MAINTENANCE')
                || in_array($key, ['EDUFY_DB_ADMIN_USER', 'EDUFY_DB_ADMIN_PASSWORD'], true)) {
                unset($env[$key]);
            }
        }
    }
    $process = proc_open(array_merge([PHP_BINARY, __DIR__.'/../bin/db'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env);
    if (! is_resource($process)) {
        throw new RuntimeException('Could not start db command.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
};
$cli = static function (string $service, string $producer, string $name, array $keys, array $flags = []) use ($command, $check): array {
    [$exit, $out, $err] = $command(array_merge(['reconcile-recipients', $service, $producer, $name, '1'], $keys, $flags), $service);
    $check($exit === 0, 'operator command succeeds: '.$service.' '.implode(' ', $flags).' '.$err);

    return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
};
$facts = 'analytics.school_facts.published';
$jurisdiction = 'gov.school.jurisdiction_changed';
$factKey = 'government.school_fact_inputs';
$projection = 'school.jurisdiction_projection';
$recalculate = 'gov.recalculate_ministry_stats';
$historicalState = static function () use ($admin): array {
    $out = [];
    foreach (['publications', 'deliveries', 'consumers', 'cursors'] as $table) {
        $out[$table] = $admin->query('SELECT to_jsonb(t)::text FROM integration.'.$table.' AS t ORDER BY to_jsonb(t)::text')->fetchAll(PDO::FETCH_COLUMN);
    }

    return $out;
};
$catalog = static fn (): array => $admin->query('SELECT to_jsonb(c)::text FROM integration.catalog AS c ORDER BY producer, name, version')->fetchAll(PDO::FETCH_COLUMN);
$append = static function (PDO $db, string $producer, string $name, string $keys, int $number): void {
    $id = sprintf('01930000-0000-7000-8000-%012x', $number);
    $query = $db->prepare("SELECT integration.appendevt(?, ?::uuid, ?, 1, ?::text[], '{}'::jsonb, NULL, NULL, now(), 'system', NULL, '01930000-0000-7000-8000-000000000001'::uuid, false)");
    $query->execute([$producer, $id, $name, $keys]);
};

// Check the exact function under every planned real LOGIN, independently of the installer's allowlist.
[$exit, $roleJson, $err] = $command(['roles']);
$check($exit === 0, 'planned LOGIN inventory is available: '.$err);
$roles = json_decode($roleJson, true, flags: JSON_THROW_ON_ERROR)['roles'];
$allowed = ['school_maintenance', 'government_maintenance', 'moderation_maintenance', 'commerce_maintenance'];
$truth = static fn (mixed $value): bool => in_array($value, [true, 't', '1', 1], true);
// Resolve as admin so LOGINs without schema USAGE can inspect the exact function's ACL by OID.
$functionOid = (int) $admin->query("SELECT 'integration.reconcilerecipients(text,text,integer,text[],boolean)'::regprocedure::oid")->fetchColumn();
$check($functionOid > 0, 'canonical reconciliation function exists for all-LOGIN ACL checks');
foreach ($roles as $role) {
    if (! $role['login']) {
        continue;
    }
    $as = match ($role['role']) {
        'school_runtime' => $school,
        'government_runtime' => $government,
        default => $login($role['role']),
    };
    $as->exec('SET ROLE NONE');
    $acl = $as->query("SELECT session_user::text AS login, current_user::text AS effective,
        has_function_privilege(current_user, {$functionOid}::oid, 'EXECUTE') AS exec,
        has_schema_privilege(current_user, 'integration', 'USAGE') AS usage,
        has_schema_privilege(current_user, 'integration', 'CREATE') AS create")->fetch(PDO::FETCH_ASSOC);
    $onList = in_array($role['role'], $allowed, true);
    $check($acl['login'] === $role['role'] && $acl['effective'] === $role['role'] && $truth($acl['exec']) === $onList,
        $role['role'].' has exactly the declared canonical reconciliation ACL');
    if (! $onList) {
        $refuse(fn () => $reconcile($as, 'analytics', $facts, '{'.$factKey.'}', true), '42501',
            $role['role'].' cannot call canonical reconciliation');
    } else {
        $check($truth($acl['usage']) && ! $truth($acl['create']), $role['role'].' has integration USAGE without CREATE');
        $transport = $as->query("SELECT c.relname,
            has_table_privilege(session_user, c.oid, 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') AS access
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'integration' AND c.relkind IN ('r','p') ORDER BY c.relname")->fetchAll(PDO::FETCH_ASSOC);
        $check(count($transport) >= 6 && array_filter($transport, static fn (array $t): bool => $truth($t['access'])) === [],
            $role['role'].' has no transport table privileges');
        foreach ($transport as $table) {
            // Names come from the guarded catalog, and are quoted as SQL identifiers.
            $tableName = 'integration."'.str_replace('"', '""', $table['relname']).'"';
            $refuse(fn () => $as->query('SELECT * FROM '.$tableName.' LIMIT 0'), '42501', $role['role'].' cannot SELECT '.$tableName);
            $refuse(fn () => $as->exec('DELETE FROM '.$tableName.' WHERE false'), '42501', $role['role'].' cannot DELETE '.$tableName);
        }
        $refuse(fn () => $as->exec('UPDATE integration.catalog SET status = status WHERE false'), '42501', $role['role'].' cannot UPDATE transport pins');
        $refuse(fn () => $as->exec('INSERT INTO integration.catalog SELECT * FROM integration.catalog WHERE false'), '42501', $role['role'].' cannot INSERT transport pins');
        $refuse(fn () => $as->exec('CREATE TABLE integration.unclassified_object_probe (id integer)'), '42501', $role['role'].' cannot CREATE in integration');
        $refuse(fn () => $as->exec('SET ROLE integration_owner'), '42501', $role['role'].' cannot assume the transport owner');
    }
    $as = null;
}

// The first publication pins the owner registry and creates a pending Commerce delivery.
foreach ([
    ['school', 'Contingent', 'contingent.school_enrollment.closed'],
    ['school', 'SchoolOrg', 'school.billing_profile.changed'],
    ['government', 'Government', $jurisdiction],
] as [$service, $module, $name]) {
    $registry = json_decode(file_get_contents(__DIR__."/../../modules/{$service}/{$module}/resources/events-registry.json"), true, flags: JSON_THROW_ON_ERROR);
    $entry = array_find($registry['events'], static fn (array $event): bool => $event['name'] === $name && $event['schema_version'] === 1);
    $admin->beginTransaction();
    $admin->exec("SET LOCAL SESSION AUTHORIZATION {$service}_runtime");
    $append($admin, explode('.', $name)[0], $name, '{'.implode(',', $entry['subscribers']).'}', 1);
    $admin->exec('RESET SESSION AUTHORIZATION');
    $check((int) $admin->query("SELECT count(*) FROM integration.deliveries WHERE consumer_key = 'commerce.tariffler_authority' AND state = 'pending'")->fetchColumn() === 1,
        $name.' creates a pending Commerce authority delivery');
    $admin->rollBack();
}

// Both empty catalogs stay empty, including an explicitly requested apply.
$empty = $cli('school', 'analytics', $facts, [$factKey]);
$emptyApply = $cli('government', 'gov', $jurisdiction, [$projection], ['--apply']);
$check($empty['catalog_exists'] === false && $empty['mode'] === 'dry-run' && $emptyApply['catalog_exists'] === false
    && $emptyApply['added'] === [] && $catalog() === [] && $historicalState() === array_fill_keys(['publications', 'deliveries', 'consumers', 'cursors'], []),
    'empty-catalog preview/apply manufacture neither pins nor events');

$append($school, 'analytics', $facts, '{}', 1);
$append($government, 'gov', $jurisdiction, '{legacy.receiver}', 2);
// Include completed historical custody, not only pending deliveries.
$admin->exec("UPDATE integration.deliveries SET state = 'completed' WHERE consumer_key = 'legacy.receiver'");
$admin->exec("UPDATE integration.publications SET delivered_at = now() WHERE producer = 'gov'");
$before = $catalog();
$history = $historicalState();
[$exit, , $err] = $command(['provision']);
$check($exit === 0 && $catalog() === $before && $historicalState() === $history, 'provisioning installs idempotently without reconciling data: '.$err);

// Exercise each authorized producer/name/version and its allowed recipients.
$cases = [
    ['school', 'analytics', $facts, 1, [$factKey]],
    ['government', 'gov', $jurisdiction, 1, ['commerce.tariffler_authority', $recalculate, $projection]],
    ['school', 'contingent', 'contingent.school_enrollment.closed', 1, ['commerce.tariffler_authority']],
    ['school', 'school', 'school.billing_profile.changed', 1, ['commerce.tariffler_authority']],
    ['moderation', 'moderation', 'moderation.sanction.issued', 2, ['contingent.staff_sanctions']],
    ['moderation', 'moderation', 'moderation.sanction.revoked', 1, ['contingent.staff_sanctions']],
    ['moderation', 'moderation', 'moderation.sanction.expired', 1, ['contingent.staff_sanctions']],
    ['moderation', 'moderation', 'moderation.appeal.resolved', 2, ['contingent.staff_sanctions']],
];
$seed = $admin->prepare("INSERT INTO integration.catalog (producer, name, version, recipients, status) VALUES (?, ?, ?, '{}'::text[], 'active')");
foreach ($cases as [$service, $producer, $name, $version, $requested]) {
    if (! in_array($name, [$facts, $jurisdiction], true)) {
        $seed->execute([$producer, $name, $version]);
    }
}
$before = $catalog();
$readPins = static function (string $producer, string $name, int $version) use ($admin): array {
    $query = $admin->prepare('SELECT array_to_json(recipients)::text FROM integration.catalog WHERE producer = ? AND name = ? AND version = ?');
    $query->execute([$producer, $name, $version]);

    return json_decode($query->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
};
$restorePins = $admin->prepare('UPDATE integration.catalog SET recipients = ?::text[] WHERE producer = ? AND name = ? AND version = ?');
foreach ($cases as [$service, $producer, $name, $version, $requested]) {
    $as = $operator($service);
    $label = $service.' '.$name.' v'.$version;
    $keys = '{'.implode(',', $requested).'}';
    [$foreignProducer, $foreignName, $foreignKey] = $service === 'school'
        ? ['gov', $jurisdiction, $projection] : ['analytics', $facts, $factKey];
    $refuse(fn () => $reconcile($as, $foreignProducer, $foreignName, '{'.$foreignKey.'}', true), '42501', $label.' rejects a foreign producer');
    $refuse(fn () => $reconcile($as, $producer, $foreignName, $keys, true, $version), '42501', $label.' rejects a foreign event prefix');
    $refuse(fn () => $reconcile($as, $producer, $name, $keys, true, $version + 1), '22023', $label.' rejects an unauthorized version');
    if ($version === 2) {
        $refuse(fn () => $reconcile($as, $producer, $name, $keys, true, 1), '22023', $label.' rejects its legacy version');
    }
    foreach (['{school.unapproved}', '{'.implode(',', $requested).',school.unapproved}', '{}', '{NULL}', null] as $invalid) {
        $refuse(fn () => $reconcile($as, $producer, $name, $invalid, true, $version), '22023', $label.' rejects invalid recipients '.var_export($invalid, true));
    }
    $refuse(fn () => $reconcile($as, $producer, $name, $keys, null, $version), '22023', $label.' rejects a null apply flag');
    $check($catalog() === $before && $historicalState() === $history, $label.' denials preserve all pins and history');
    $originalPins = $readPins($producer, $name, $version);
    $preview = $reconcile($as, $producer, $name, $keys, false, $version);
    $check($preview['catalog_exists'] === true && $preview['applied'] === false && $preview['requested'] === $requested
        && $preview['missing'] === $requested && $preview['added'] === [] && $preview['recipients_before'] === $originalPins
        && $catalog() === $before, $label.' preview reports only authorized missing keys without mutation');
    $defaultPreview = $as->prepare('SELECT integration.reconcilerecipients(?, ?, ?::integer, ?::text[])');
    $defaultPreview->execute([$producer, $name, $version, $keys]);
    $check(json_decode($defaultPreview->fetchColumn(), true, flags: JSON_THROW_ON_ERROR) === $preview && $catalog() === $before,
        $label.' omitted apply argument defaults to preview');
    $applied = $reconcile($as, $producer, $name, $keys, true, $version);
    $check($applied['added'] === $requested && $applied['recipients_before'] === $originalPins
        && $readPins($producer, $name, $version) === array_merge($originalPins, $requested), $label.' apply adds exactly the requested keys');
    $pins = $catalog();
    $repeat = $reconcile($as, $producer, $name, $keys, true, $version);
    $check($repeat['missing'] === [] && $repeat['added'] === [] && $catalog() === $pins && $historicalState() === $history,
        $label.' repeated apply is idempotent and creates no historical work');
    $defaultPreview = null;
    $as = null;
    // Restore only this run's fixture pins so the original rollback, lock and tombstone proofs keep their inputs.
    $restorePins->execute(['{'.implode(',', $originalPins).'}', $producer, $name, $version]);
    $check($catalog() === $before && $historicalState() === $history, $label.' fixture restoration preserves all other state');
}

foreach ([$school, $government, $login('school_migrator'), $admin] as $caller) {
    $refuse(fn () => $reconcile($caller, 'analytics', $facts, '{'.$factKey.'}', true), '42501',
        'runtime, migrator and unauthenticated admin cannot reconcile');
}
$maintenance = $operator('school');
$refuse(fn () => $reconcile($maintenance, 'gov', $jurisdiction, '{'.$projection.'}', true), '42501', 'School maintenance cannot control Government');
$refuse(fn () => $reconcile($maintenance, 'analytics', $jurisdiction, '{'.$projection.'}', true), '42501', 'foreign event name cannot borrow a producer identity');
$refuse(fn () => $reconcile($maintenance, 'school', $facts, '{'.$factKey.'}', true), '22023', 'same-owner wrong producer alias is not the known producer');
$refuse(fn () => $reconcile($maintenance, 'analytics', $facts, '{'.$factKey.'}', true, 2), '22023', 'unknown version is refused');
$refuse(fn () => $reconcile($maintenance, 'analytics', 'analytics.unknown', '{'.$factKey.'}', true), '22023', 'unknown name is refused');
$refuse(fn () => $reconcile($maintenance, 'analytics', $facts, '{'.$factKey.',school.unapproved}', true), '22023', 'mixed authorized and unauthorized keys reject the entire request');
$refuse(fn () => $reconcile($maintenance, 'analytics', $facts, '{}', true), '22023', 'empty recipient request is refused');
$refuse(fn () => $reconcile($maintenance, 'analytics', $facts, '{NULL}', true), '22023', 'null recipient cannot bypass the allowlist');
$check($catalog() === $before && $historicalState() === $history, 'all denied calls leave catalog and history intact');

// Function changes are transactional and serialize against recipient retirement.
$maintenance->beginTransaction();
$pending = $reconcile($maintenance, 'analytics', $facts, '{'.$factKey.'}', true);
$check($pending['added'] === [$factKey] && $catalog() === $before, 'uncommitted additions are invisible to other sessions');
$school->exec("SET lock_timeout = '100ms'");
$refuse(fn () => $school->query("SELECT integration.retirerecipient('analytics', '$facts', 1, '$factKey')"), '55P03', 'catalog row lock serializes a racing retirement');
$school->exec('RESET lock_timeout');
$maintenance->rollBack();
$maintenance = null;
$check($catalog() === $before && $historicalState() === $history, 'rollback restores the complete pre-reconciliation state');

$preview = $cli('school', 'analytics', $facts, [$factKey]);
$check($preview['mode'] === 'dry-run' && $preview['missing'] === [$factKey] && $preview['added'] === []
    && $catalog() === $before, 'default dry-run detects missing recipients without changing pins');
$preview = $cli('government', 'gov', $jurisdiction, [$projection], ['--dry-run']);
$check($preview['missing'] === [$projection] && $preview['recipients_before'] === ['legacy.receiver'] && $catalog() === $before,
    'explicit dry-run retains the old recipient set');

foreach ([['--apply=false'], ['--dry-run=false'], ['--apply', '--dry-run'], ['--appl']] as $flags) {
    [$exit] = $command(array_merge(['reconcile-recipients', 'school', 'analytics', $facts, '1', $factKey], $flags), 'school');
    $check($exit === 64 && $catalog() === $before, 'ambiguous or misspelled mutation flag is refused: '.implode(' ', $flags));
}

$admin->exec("UPDATE integration.catalog SET status = 'retired' WHERE producer = 'analytics'");
$maintenance = $operator('school');
$refuse(fn () => $reconcile($maintenance, 'analytics', $facts, '{'.$factKey.'}', true), '22023', 'inactive catalog cannot gain recipients');
$maintenance = null;
$admin->exec("UPDATE integration.catalog SET status = 'active' WHERE producer = 'analytics'");

$applied = $cli('school', 'analytics', $facts, [$factKey, $factKey], ['--apply']);
$check($applied['added'] === [$factKey] && $applied['mode'] === 'apply', 'apply deduplicates explicitly authorized additions');
$applied = $cli('government', 'gov', $jurisdiction, [$projection], ['--apply']);
$check($applied['added'] === [$projection] && $applied['recipients_before'] === ['legacy.receiver'], 'apply preserves existing recipients and adds only requested keys');
$pins = $catalog();
$repeat = $cli('school', 'analytics', $facts, [$factKey], ['--apply']);
$check($repeat['missing'] === [] && $repeat['added'] === [] && $catalog() === $pins, 'repeated apply is idempotent');
$check($historicalState() === $history, 'apply never rewrites publications, completed delivery custody, consumers or cursors');

// The first key is tombstoned while absent; the second while already pinned.
$government->query("SELECT integration.retirerecipient('gov', '$jurisdiction', 1, '$recalculate')");
$government->query("SELECT integration.retirerecipient('gov', '$jurisdiction', 1, '$projection')");
$pins = $catalog();
$retired = $cli('government', 'gov', $jurisdiction, [$recalculate, $projection], ['--apply']);
$check($retired['tombstoned'] === [$recalculate, $projection] && $retired['missing'] === [] && $retired['added'] === []
    && $catalog() === $pins, 'apply never adds an absent tombstoned key or revives a pinned tombstoned key');

// A duplicate cannot gain retroactive recipients; genuinely new publications see the revised pins.
$append($school, 'analytics', $facts, '{'.$factKey.'}', 1);
$append($government, 'gov', $jurisdiction, '{'.$projection.'}', 2);
$check($historicalState() === $history, 'duplicate historical events do not gain deliveries or alter completion');
$append($school, 'analytics', $facts, '{}', 3);
$append($government, 'gov', $jurisdiction, '{'.$recalculate.','.$projection.'}', 4);
$keys = static fn (int $number): array => $admin->query("SELECT consumer_key FROM integration.deliveries WHERE event_id = '".sprintf('01930000-0000-7000-8000-%012x', $number)."' ORDER BY consumer_key")->fetchAll(PDO::FETCH_COLUMN);
$check($keys(3) === [$factKey], 'future School facts use the reconciled catalog even with the old append argument');
$check($keys(4) === ['legacy.receiver'], 'future jurisdiction events keep old recipients and omit every tombstone');
$config = $admin->query("SELECT pg_get_userbyid(proowner) AS owner, prosecdef, array_to_json(proconfig)::text AS config,
    pg_get_function_result(oid) AS result, pronargdefaults AS defaults, pg_get_expr(proargdefaults, 0) AS default_expr
    FROM pg_proc WHERE oid = 'integration.reconcilerecipients(text,text,integer,text[],boolean)'::regprocedure")->fetch(PDO::FETCH_ASSOC);
$check($config['owner'] === 'integration_owner' && $truth($config['prosecdef']) && json_decode($config['config'], true) === ['search_path=pg_catalog, pg_temp']
    && $config['result'] === 'jsonb' && (int) $config['defaults'] === 1 && $config['default_expr'] === 'false',
    'reconciliation retains a dedicated definer owner and trusted search path');
$refuse(fn () => $school->query('SELECT * FROM integration.catalog'), '42501', 'runtime still cannot access catalog tables');

$commerce = $login('commerce_runtime');
$commerceOperator = $operator('commerce');
foreach ([
    ['commerce', 'commerce.order.paid'],
    ['commerce', 'commerce.subscription.changed'],
    ['billing', 'billing.invoice.issued'],
] as $offset => [$producer, $name]) {
    $legacy = 100 + 2 * $offset;
    $append($commerce, $producer, $name, '{}', $legacy);
    $check($keys($legacy) === [], "{$name} initially has a pinned empty catalog");
    $check($cli('commerce', $producer, $name, ['notify.route_event'], ['--apply'])['added'] === ['notify.route_event'],
        "{$name} can add Notifications through the Commerce maintenance login");
    $append($commerce, $producer, $name, '{}', $legacy + 1);
    $check($keys($legacy) === [] && $keys($legacy + 1) === ['notify.route_event'],
        "{$name} reconciliation only changes future delivery");
}
$refuse(fn () => $reconcile($commerceOperator, 'billing', 'billing.invoice.issued', '{notify.other}', true),
    '22023', 'Commerce maintenance cannot attach an unapproved subscriber');
echo 'recipient reconciliation: '.$passed.' pass'.PHP_EOL;
