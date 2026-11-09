<?php

declare(strict_types=1);

ini_set('output_buffering', '0');
ini_set('implicit_flush', '1');
ob_implicit_flush(true);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
require $appRoot.'/vendor/autoload.php';
$app = ServiceWorker::boot();
[$script, $key, $level, $id, $value, $revision, $token] = $argv;
DB::select("SELECT set_config('application_name', ?, false)", ['settings-worker-'.$token]);
DB::statement("SET statement_timeout TO '60s'");
$trace = TestResourceGuard::storageRoot().'/policy-snapshot-worker-'.$token.'.txt';
file_put_contents($trace, "ready\n");
echo "READY\n";
flush();
$operation = function () use ($key, $level, $id, $value, $revision): void {
    $settings = app(SettingsPort::class);
    if (! in_array($level, ['school', 'platform', 'user', 'ministry', 'club'], true)) {
        $settings->registerScope($level, fn (): bool => true);
    }
    foreach (['country', 'region'] as $extra) {
        if ($extra !== $level) {
            $settings->registerScope($extra, fn (): bool => true);
        }
    }
    $settings->put(key: $key, level: $level, scopeId: $id === '-' ? null : $id,
        value: (int) $value, expectedRevision: $revision === '-' ? null : (int) $revision);
};
file_put_contents($trace, "before\n", FILE_APPEND);
try {
    $tenant = app(TenantContext::class);
    $level === 'school'
        ? $tenant->runFor(new TenantKey('school', $id), $operation)
        : $tenant->runFor(TenantKey::platform(), $operation);
    file_put_contents($trace, "result OK\n", FILE_APPEND);
    echo "OK\n";
} catch (ValidationException $error) {
    file_put_contents($trace, 'validation '.$error->getMessage()."\nresult CONFLICT\n", FILE_APPEND);
    echo "CONFLICT\n";
} catch (Throwable $error) {
    file_put_contents($trace, $error::class.': '.$error->getMessage()."\nresult ERROR\n", FILE_APPEND);
    echo $error::class.': '.$error->getMessage()."\nERROR\n";
}
file_put_contents($trace, "after\n", FILE_APPEND);
while (ob_get_level() > 0) {
    ob_end_flush();
}
flush();
exit(0);
