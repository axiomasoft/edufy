<?php

declare(strict_types=1);

/*
 * A3.2 connection hygiene under a real runtime LOGIN: boots apps/<service> (env DB_* = <schema>_runtime, set by
 * tools/tests/db-clean-install.sh), leaves session state behind like a job would (session-level edufy.* marker,
 * lock_timeout, search_path, a session advisory lock), fires the queue's JobProcessing event and asserts the next job
 * starts clean. Usage: php tools/tests/db-connection-hygiene.php <service>   Exit 0 = all assertions hold.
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

$user = $value('SELECT current_user');
$check('runs as the runtime LOGIN', str_ends_with((string) $user, '_runtime'), (string) $user);
$path = $value('SHOW search_path');
// previous job leaves state behind
DB::select("SELECT set_config('edufy.tenant_probe', 'school-a', false)");
DB::statement("SET lock_timeout = '9s'");
DB::statement('SET search_path TO pg_catalog');
DB::select('SELECT pg_advisory_lock(424242)');
$check('leftover state is visible before the next job', $value("SELECT current_setting('edufy.tenant_probe', true)") === 'school-a');

$job = new SyncJob($app, json_encode(['uuid' => 'hygiene', 'job' => 'none', 'data' => []]) ?: '{}', 'sync', 'default');
$app['events']->dispatch(new JobProcessing('sync', $job));

$check('session marker cleared', in_array($value("SELECT current_setting('edufy.tenant_probe', true)"), [null, ''], true));
$check('lock_timeout back to the role default', $value('SHOW lock_timeout') !== '9s');
$check('search_path re-applied', $value('SHOW search_path') === $path, (string) $value('SHOW search_path').' vs '.$path);
$check('session advisory locks released', (int) $value("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()") === 0);

DB::beginTransaction();
DB::select("SELECT set_config('edufy.tenant_probe', 'in-tx', true)");
$app['events']->dispatch(new JobProcessing('sync', $job));
$check('an open transaction is never reset underneath', $value("SELECT current_setting('edufy.tenant_probe', true)") === 'in-tx');
DB::rollBack();

echo 'db-connection-hygiene: '.($fail === 0 ? 'OK' : "{$fail} failed")."\n";
exit($fail === 0 ? 0 : 1);
