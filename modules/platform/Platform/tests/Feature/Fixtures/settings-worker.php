<?php

declare(strict_types=1);

ini_set('output_buffering', '0');
ini_set('implicit_flush', '1');
ob_implicit_flush(true);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
require $appRoot.'/vendor/autoload.php';
$withDatabase = (getenv('EDUFY_TEST_DATABASE') ?: 'guarded') !== 'none';
TestResourceGuard::configure($appRoot, [], $withDatabase);
/** @var Application $app */
$app = require $appRoot.'/bootstrap/app.php';
$envDir = TestResourceGuard::storageRoot().'/env';
if (! is_dir($envDir)) {
    mkdir($envDir, 0o700, true);
}
if (! is_file($envDir.'/.env')) {
    touch($envDir.'/.env');
}
$app->useEnvironmentPath($envDir);
$app->loadEnvironmentFrom('.env');
$providers = getenv('EDUFY_TEST_PROVIDERS');
if (is_string($providers) && $providers !== '') {
    RegisterProviders::merge([], $providers);
}
$app->make(Kernel::class)->bootstrap();
$storage = TestResourceGuard::storageRoot();
$app->useStoragePath($storage);
$config = $app['config'];
$config->set('filesystems.default', 'testing');
foreach (['testing' => 'app/testing', 'local' => 'app/private', 'public' => 'app/public'] as $disk => $path) {
    $config->set('filesystems.disks.'.$disk, ['driver' => 'local', 'root' => $storage.'/'.$path, 'throw' => true]);
}
$owner = getenv('EDUFY_TEST_DB_OWNER');
TestResourceGuard::assertSafe($app, [], TestResourceGuard::DEFAULT_DISKS, $withDatabase, is_string($owner) && $owner !== '' ? $owner : null);
[$script, $key, $level, $id, $value, $revision, $token] = $argv;
DB::select("SELECT set_config('application_name', ?, false)", ['settings-worker-'.$token]);
DB::statement("SET statement_timeout TO '60s'");
$trace = TestResourceGuard::storageRoot().'/b41-worker-'.$token.'.txt';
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
