<?php

declare(strict_types=1);

/*
 * Connection hygiene under a real runtime LOGIN: boots apps/<service> (env DB_* = <schema>_runtime, set by
 * tools/tests/db-clean-install.sh after db provision), leaves session state behind like a job would (edufy.* markers,
 * application_name, timeouts, search_path, a session advisory lock), and fires the queue's JobProcessing event.
 * Usage: php tools/tests/db-connection-hygiene.php [service]   Exit 0 = all assertions hold.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;

$service = $argv[1] ?? 'school';
$root = dirname(__DIR__, 2);
require $root."/apps/{$service}/vendor/autoload.php";
$app = require $root."/apps/{$service}/bootstrap/app.php";
$app->make(Kernel::class)->bootstrap();

$fail = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$fail): void {
    echo ($ok ? 'PASS' : 'FAIL')." hygiene {$name}".($ok || $detail === '' ? '' : " ({$detail})")."\n";
    $fail += $ok ? 0 : 1;
};
$value = static fn (string $sql): mixed => array_values((array) DB::selectOne($sql))[0];

$user = $value('SELECT session_user');
$check('runs as the runtime LOGIN', str_ends_with((string) $user, '_runtime'), (string) $user);
$path = $value('SHOW search_path');
$applicationName = $value("SELECT reset_val FROM pg_settings WHERE name = 'application_name'");
$markers = [
    'edufy.tenant_probe' => 'school-a',
    'edufy.tenant_id' => '01920000-0000-7000-8000-000000000001',
    'edufy.tenant_type' => 'school',
];
$timeouts = [
    'lock_timeout' => ['250ms', '1s'],
    'statement_timeout' => ['900ms', '5s'],
    'idle_in_transaction_session_timeout' => ['2500ms', '10s'],
];

// previous job leaves state behind
foreach ($markers as $name => $marker) {
    DB::select('SELECT set_config(?, ?, false)', [$name, $marker]);
    $check("{$name} visible before the next job", $value("SELECT current_setting('{$name}', true)") === $marker);
}
foreach ($timeouts as $guc => [$override]) {
    DB::statement("SET {$guc} = '{$override}'");
}
DB::statement("SET application_name = 'hygiene-previous-job'");
DB::statement('SET search_path TO pg_catalog');
DB::select('SELECT pg_advisory_lock(424242)');

$job = new SyncJob($app, json_encode(['uuid' => 'hygiene', 'job' => 'none', 'data' => []]) ?: '{}', 'sync', 'default');
$app['events']->dispatch(new JobProcessing('sync', $job));

foreach (array_keys($markers) as $name) {
    $check("{$name} cleared", in_array($value("SELECT current_setting('{$name}', true)"), [null, ''], true));
}
foreach ($timeouts as $guc => [, $default]) {
    $actual = $value("SHOW {$guc}");
    $check("{$guc} restored to {$default}", $actual === $default, (string) $actual);
}
$check('application_name reset', $value('SHOW application_name') === $applicationName);
$check('search_path re-applied', $value('SHOW search_path') === $path, (string) $value('SHOW search_path').' vs '.$path);
$check('session advisory locks released', (int) $value("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()") === 0);

DB::beginTransaction();
DB::select("SELECT set_config('edufy.tenant_probe', 'in-tx', true)");
$app['events']->dispatch(new JobProcessing('sync', $job));
$check('an open transaction is never reset underneath', $value("SELECT current_setting('edufy.tenant_probe', true)") === 'in-tx');
DB::rollBack();

echo 'db-connection-hygiene: '.($fail === 0 ? 'OK' : "{$fail} failed")."\n";
exit($fail === 0 ? 0 : 1);
