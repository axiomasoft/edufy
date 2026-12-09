<?php

declare(strict_types=1);

/*
 * Connection hygiene under a real runtime LOGIN: boots apps/<service> (env DB_* = <schema>_runtime, set by
 * tools/tests/db-clean-install.sh after db provision), leaves session state behind like a job would (edufy.* markers,
 * application_name, timeouts, search_path, a session advisory lock), and fires the queue's JobProcessing event.
 * Usage: php tools/tests/db-connection-hygiene.php [service]   Exit 0 = all assertions hold.
 */

use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Database\Tenancy\TenantSqlTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

$service = $argv[1] ?? 'school';
$root = dirname(__DIR__, 2);
require $root."/apps/{$service}/vendor/autoload.php";
$app = require $root."/apps/{$service}/bootstrap/app.php";
$app->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
    $app['config']->set('queue.central_jobs', ['HygieneProbe@handle']);
});
$app->make(Kernel::class)->bootstrap();
// A bootstrap-installed console exception handler can render a failed probe with exit code zero.
set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, 'FAIL hygiene: '.$e->getMessage()."\n");
    exit(1);
});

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

$newJob = static fn () => new SyncJob($app, json_encode(['uuid' => 'hygiene', 'job' => 'HygieneProbe@handle', 'data' => []]) ?: '{}', 'sync', 'default');
$job = $newJob();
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

$app['events']->dispatch(new JobAttempted('sync', $job));

DB::beginTransaction();
DB::select("SELECT set_config('edufy.tenant_probe', 'in-tx', true)");
$job = $newJob();
$app['events']->dispatch(new JobProcessing('sync', $job));
$check('an open transaction is never reset underneath', $value("SELECT current_setting('edufy.tenant_probe', true)") === 'in-tx');
DB::rollBack();
$app['events']->dispatch(new JobAttempted('sync', $job));

$runtime = $app->make(TenantRuntime::class);
$sqlTx = $app->make(TenantSqlTransaction::class);
$school = new TenantKey('school', $markers['edufy.tenant_id']);
$settings = static fn (): array => array_values((array) DB::selectOne(
    "SELECT current_setting('edufy.tenant_type', true) AS type, current_setting('edufy.tenant_id', true) AS id",
    [],
    false,
));
$checkCleared = static function (string $after) use ($settings, $check, $sqlTx): void {
    [$type, $id] = $settings();
    $check("tenant settings cleared after {$after}", in_array($type, [null, ''], true) && in_array($id, [null, ''], true));
    $check("tenant transaction inactive after {$after}", ! $sqlTx->isActive());
};

$selection = Selection::tenant(new IsolationIdentity('school', $school->id), new ProfileRef('laravel-scoped', 1));
$runtime->run($selection, new Purpose('edufy:hygiene'), function () use ($sqlTx, $app, $newJob, $school, $settings, $check, $checkCleared): void {
    $job = $newJob();
    $sqlTx->run(function () use ($app, $job, $school, $settings, $check, $sqlTx): void {
        $check('tenant settings visible inside transaction', $settings() === ['school', $school->id]);
        $app['events']->dispatch(new JobProcessing('sync', $job));
        $check('JobProcessing preserves the active tenant transaction', $sqlTx->isActive() && $settings() === ['school', $school->id]);
    });
    $app['events']->dispatch(new JobAttempted('sync', $job));
    $checkCleared('commit');

    $rollback = new RuntimeException('roll back the tenant transaction');
    try {
        $sqlTx->run(function () use ($rollback, $settings, $school, $check): never {
            $check('tenant settings visible before rollback', $settings() === ['school', $school->id]);
            throw $rollback;
        });
        $check('rollback exception propagated', false);
    } catch (RuntimeException $e) {
        $check('rollback exception propagated', $e === $rollback);
    }
    $checkCleared('rollback');
});

echo 'db-connection-hygiene: '.($fail === 0 ? 'OK' : "{$fail} failed")."\n";
exit($fail === 0 ? 0 : 1);
