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
$reconcile = static function (PDO $db, string $producer, string $name, string $keys, bool $apply = false, int $version = 1): array {
    $query = $db->prepare('SELECT integration.reconcilerecipients(?, ?, ?::integer, ?::text[], ?::boolean)');
    $query->execute([$producer, $name, $version, $keys, $apply ? 'true' : 'false']);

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
$config = $admin->query("SELECT pg_get_userbyid(proowner) AS owner, prosecdef, array_to_json(proconfig)::text AS config FROM pg_proc WHERE oid = 'integration.reconcilerecipients(text,text,integer,text[],boolean)'::regprocedure")->fetch(PDO::FETCH_ASSOC);
$check($config['owner'] === 'integration_owner' && $config['prosecdef'] && json_decode($config['config'], true) === ['search_path=pg_catalog'],
    'reconciliation retains a dedicated definer owner and trusted search path');
$refuse(fn () => $school->query('SELECT * FROM integration.catalog'), '42501', 'runtime still cannot access catalog tables');
echo 'recipient reconciliation: '.$passed.' pass'.PHP_EOL;
