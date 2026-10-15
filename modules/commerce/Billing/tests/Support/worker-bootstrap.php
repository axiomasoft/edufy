<?php

declare(strict_types=1);

// C4.1: bootstrap of a commerce (Billing) concurrency worker (same shape as SchoolOrg's C1.1 worker-bootstrap) under tools/bin/test (replaces the removed root tests/bootstrap.php):
// the app under test (EDUFY_TEST_APP), the run storage and the guarded run database of the parent test. The commerce
// module test namespaces are autoloaded from their sources, as the module harness does.

use Edufy\Testing\TestResourceGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
require $appRoot.'/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    foreach (['Billing', 'Marketplace'] as $module) {
        $prefix = $module.'\\Tests\\';
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__, 3).'/'.$module.'/tests/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});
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

return $app;
