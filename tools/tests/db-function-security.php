<?php

declare(strict_types=1);

use function EdufyTools\admin;
use function EdufyTools\artisan;
use function EdufyTools\functionSecurityViolation;
use function EdufyTools\plannedRoles;
use function EdufyTools\schemas;

require __DIR__.'/../bin/db';

$root = dirname(__DIR__, 2);
$installer = new ReflectionFunction('EdufyTools\\installCanonicalReference');
$body = implode('', array_slice(file($installer->getFileName()), $installer->getStartLine() - 1,
    $installer->getEndLine() - $installer->getStartLine() + 1));
$cursor = 0;
foreach (['$db->beginTransaction();', 'try {', 'GRANT USAGE', 'CREATE OR REPLACE FUNCTION', 'OWNER TO identity_k1',
    'FROM PUBLIC', 'GRANT EXECUTE', 'FROM identity_k1', '$db->commit();', 'catch (\\Throwable', '$db->inTransaction()',
    '$db->rollBack();', 'throw $error;'] as $step) {
    $position = strpos($body, $step, $cursor);
    if ($position === false) {
        throw new RuntimeException("Missing or out-of-order K1 transaction step: {$step}");
    }
    $cursor = $position + strlen($step);
}
echo "PASS K1 transaction covers function creation, ownership and grants, with rollback on error.\n";

// pg_proc flags can also arrive as text in an exported catalog. Only complete
// identifiers may match, and only integration may include its own schema.
foreach ([
    ['school', true, '"pg_catalog", "pg_temp"', true],
    ['integration', 't', 'pg_catalog, integration, pg_temp', true],
    ['school', '1', 'pg_catalog, integration, pg_temp', false],
    ['integration', 1, 'integration, pg_catalog, pg_temp', false],
    ['integration', true, 'pg_catalog, public, pg_temp', false],
    ['school', true, 'pg_catalog, "$user", pg_temp', false],
    ['school', true, '"pg_catalog, pg_temp"', false],
    ['school', null, 'pg_catalog, pg_temp', false],
    ['integration', true, 'pg_catalog', false],
    ['integration', true, null, false],
] as [$schema, $flag, $path, $allowed]) {
    $violation = functionSecurityViolation(['schema' => $schema, 'security_definer' => $flag,
        'config' => json_encode($path === null ? [] : ["search_path={$path}"], JSON_THROW_ON_ERROR)]);
    if (($violation === null) !== $allowed) {
        throw new RuntimeException("Unexpected V7 decision for {$schema}, path {$path}");
    }
}
echo "PASS V7 catalog cases for schema order, quoted identifiers, and definer flags.\n";

$run = getenv('TEST_RUN_ID') ?: '';
if (! preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $run)) {
    throw new RuntimeException('A valid TEST_RUN_ID is required.');
}
foreach (['EDUFY_DB_HOST' => 'pgsql', 'EDUFY_DB_PORT' => '5432', 'EDUFY_DB_ADMIN_USER' => 'edufy_baseline',
    'EDUFY_DB_ADMIN_PASSWORD' => 'disposable-baseline-only'] as $key => $default) {
    if (! getenv($key)) {
        putenv("{$key}={$default}");
    }
}
$database = 'edufy_definer_'.$run;
putenv("EDUFY_DB_DATABASE={$database}");
putenv('EDUFY_DB_DISPOSABLE=1');
putenv('DB_URL');
putenv('REDIS_URL');
putenv('LOG_CHANNEL=stderr');

$server = admin('postgres');
// Provision changes cluster-wide LOGIN roles, so refuse clusters with an unmarked database.
$unmarked = $server->query("SELECT datname FROM pg_database WHERE NOT datistemplate AND datname <> 'postgres'
    AND coalesce(shobj_description(oid, 'pg_database'), '') NOT LIKE 'edufy-test-run:%'")->fetchColumn();
if ($unmarked !== false) {
    throw new RuntimeException("Use a disposable cluster: database {$unmarked} has no run marker.");
}
foreach (plannedRoles()['roles'] as $role) {
    $key = 'EDUFY_DB_PASSWORD_'.strtoupper($role['role']);
    if ($role['login'] && ! getenv($key)) {
        putenv($key.'='.bin2hex(random_bytes(18)));
    }
}
$out = $root.'/storage/hybrid/modernization/T02/'.$run;
if (! is_dir($out) && ! mkdir($out, 0777, true) && ! is_dir($out)) {
    throw new RuntimeException("Cannot create {$out}");
}
$dbCommand = static function (array $args, int $expected = 0) use ($root): void {
    $process = proc_open([PHP_BINARY, 'tools/bin/db', ...$args], [1 => STDOUT, 2 => STDERR], $pipes, $root);
    $exit = is_resource($process) ? proc_close($process) : -1;
    if ($exit !== $expected) {
        throw new RuntimeException(implode(' ', $args)." returned {$exit}, expected {$expected}");
    }
};
$verify = static function (string $stage, ?string $probe = null) use ($dbCommand, $out): void {
    $catalog = "{$out}/{$stage}-catalog.json";
    $report = "{$out}/{$stage}-verify.json";
    $dbCommand(['catalog', "--out={$catalog}"]);
    $dbCommand(['verify', "--catalog={$catalog}", "--out={$report}"], $probe === null ? 0 : 1);
    if ($probe !== null) {
        $violations = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR)['violations'];
        $v7 = array_filter($violations, static fn (array $row): bool => $row['rule'] === 'V7');
        if (array_column($v7, 'object') !== ["integration.{$probe}()"]) {
            throw new RuntimeException("Expected V7 for integration.{$probe}() in {$report}");
        }
        echo "PASS V7 rejected integration.{$probe}().\n";
    }
};
$checkAi = static function (PDO $db, string $path): void {
    $query = $db->prepare(<<<'SQL'
        SELECT count(*) FROM pg_proc WHERE oid IN ('ai.guard_ai_task_operation_identity()'::regprocedure,
            'ai.guard_ai_session_closure()'::regprocedure) AND NOT prosecdef AND ? = ANY(proconfig)
        SQL);
    $query->execute(['search_path='.$path]);
    if ((int) $query->fetchColumn() !== 2) {
        throw new RuntimeException("Expected both AiCore invoker triggers to use {$path}");
    }
};

// CREATE (without IF NOT EXISTS) reserves a fresh database. Only that database is removed.
$server->exec('CREATE DATABASE '.$database);
try {
    $server->exec('COMMENT ON DATABASE '.$database.' IS '.$server->quote('edufy-test-run:'.$run));
    $dbCommand(['provision']); // Includes integration, K1 and K2.
    $db = admin();

    // V5 checks every owner, so the clean V7 baseline needs all owner schemas migrated.
    foreach (schemas() as $service => $schema) {
        putenv("APP_SERVICES_CACHE={$out}/{$service}-services.php");
        putenv("APP_PACKAGES_CACHE={$out}/{$service}-packages.php");
        $dbCommand(['migrate', $service]);

        // Worktrees can reuse installed Composer mirrors. Apply the source upgrade
        // files with the real migrator; Laravel deduplicates installed basenames.
        $files = glob("{$root}/modules/{$service}/*/database/migrations/2026_11_30_*_harden_*_function_search_paths.php");
        if ($files === []) {
            continue;
        }
        $paths = array_map(static fn (string $file): string => '--path='.$file, $files);
        $options = ['--force', '--no-interaction', '--realpath', ...$paths];
        if (artisan($service, $schema.'_migrator', ['migrate', ...$options]) !== 0) {
            throw new RuntimeException("Source upgrade failed for {$service}");
        }
        if ($service === 'ai') {
            $query = $db->prepare('SELECT batch FROM ai.migrations WHERE migration = ?');
            $query->execute([basename($files[0], '.php')]);
            $batch = $query->fetchColumn();
            $query = null;
            if ($batch === false || artisan('ai', 'ai_migrator', ['migrate:rollback', "--batch={$batch}", '--quiet', ...$options]) !== 0) {
                throw new RuntimeException('AiCore upgrade rollback failed.');
            }
            $checkAi($db, 'pg_catalog');
            if (artisan('ai', 'ai_migrator', ['migrate', ...$options]) !== 0) {
                throw new RuntimeException('AiCore upgrade reinstallation failed.');
            }
        }
    }

    $checkAi($db, 'pg_catalog, pg_temp');
    echo "PASS both AiCore invoker triggers use the hardened search_path.\n";

    $functions = $db->query(<<<'SQL'
        SELECT n.nspname AS schema, p.proname AS name, p.oid::regprocedure AS signature,
               array_to_json(p.proconfig)::text AS config
        FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE p.prosecdef AND n.nspname NOT IN ('pg_catalog', 'information_schema', 'pg_toast')
          AND n.nspname !~ '^pg_(toast_)?temp_[0-9]+$'
          AND NOT EXISTS (SELECT FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
        SQL)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($functions as $function) {
        $transport = $function['schema'] === 'integration' && $function['name'] !== 'reconcilerecipients';
        $expected = $transport ? 'search_path=pg_catalog, integration, pg_temp' : 'search_path=pg_catalog, pg_temp';
        if (! in_array($expected, json_decode($function['config'] ?? '[]', true, flags: JSON_THROW_ON_ERROR), true)) {
            throw new RuntimeException("Unexpected search_path on {$function['signature']}: {$function['config']}");
        }
    }
    if (count($functions) < 34) {
        throw new RuntimeException('Expected the 19 hardened definers and 15 integration transport signatures.');
    }
    echo 'PASS pg_proc: '.count($functions)." definers, zero unsafe paths.\n";

    $verify('baseline');
    $probes = ['_t02_unsafe_no_pg_temp' => 'SET search_path = pg_catalog', '_t02_unsafe_no_path' => ''];
    $db->exec('SET ROLE integration_owner');
    try {
        foreach ($probes as $name => $setting) {
            $db->exec("CREATE FUNCTION integration.{$name}() RETURNS integer LANGUAGE sql SECURITY DEFINER {$setting} AS 'SELECT 1'");
            $verify($name, $name);
            $db->exec("DROP FUNCTION integration.{$name}()");
        }
    } finally {
        foreach (array_keys($probes) as $name) {
            $db->exec("DROP FUNCTION IF EXISTS integration.{$name}()");
        }
        $verify('restored');
    }
} finally {
    $db = null;
    $server->exec('DROP DATABASE '.$database.' WITH (FORCE)');
}
