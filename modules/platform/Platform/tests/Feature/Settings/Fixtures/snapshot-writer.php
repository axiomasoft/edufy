<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;
use Platform\Application\Settings\SettingsResolver;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
$report = static function (array $state): void {
    fwrite(STDOUT, json_encode($state, JSON_THROW_ON_ERROR)."\n");
    fflush(STDOUT);
};
try {
    require $appRoot.'/vendor/autoload.php';
    ServiceWorker::boot();
    config(['cache.default' => 'array']);
    [$script, $mode, $key, $value, $commitMode] = $argv;
    DB::statement("SET statement_timeout TO '15s'");
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($mode, $key, $value, $commitMode, $report): void {
        DB::beginTransaction();
        try {
            $report(['state' => 'attempt', 'pid' => (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid]);
            if ($mode === 'owner') {
                app(SettingsResolver::class)->put(key: $key, level: 'platform', scopeId: null, value: (int) $value);
            } elseif ($mode === 'forget') {
                app(SettingsResolver::class)->forget(key: $key, level: 'platform', scopeId: null);
            } elseif ($mode === 'value') {
                // The direct-SQL fixture exercises the database trigger with the same native login. Application
                // writes still go through SettingsResolver above; no SQL guard allowance is added for this fixture.
                DB::connection()->getPdo()->prepare('UPDATE set_values SET value = ?::jsonb
                WHERE definition_key = ? AND scope_type IS NULL AND scope_id IS NULL')->execute([$value, $key]);
            } elseif ($mode === 'definition') {
                DB::table('set_definitions')->where('key', $key)->update(['default_value' => $value]);
            } else {
                throw new RuntimeException('Unknown settings writer mode.');
            }
            $table = $mode === 'definition' ? 'set_definitions' : ($mode === 'forget' ? 'set_value_tombstones' : 'set_values');
            $column = $mode === 'definition' ? 'key' : 'definition_key';
            $version = DB::table($table)->where($column, $key);
            if ($table === 'set_values') {
                $version->whereNull('scope_type')->whereNull('scope_id');
            }
            $report(['state' => 'written', 'version' => (int) $version->value('change_seq')]);
            if ($commitMode !== 'immediate' && trim((string) fgets(STDIN)) !== 'commit') {
                throw new RuntimeException('Settings writer commit barrier closed.');
            }
            DB::commit();
            $report(['state' => 'committed']);
        } finally {
            DB::rollBack(0);
        }
    });
} catch (Throwable $error) {
    $report(['state' => 'failed', 'exception' => $error::class, 'message' => $error->getMessage()]);
    exit(1);
}
