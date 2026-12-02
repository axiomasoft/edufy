<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use RuntimeException;

/**
 * Boot of a concurrency worker process under tools/bin/test (test infrastructure only): the app under test
 * (EDUFY_TEST_APP), the run storage and disks, and the guarded run database of the parent test, exactly as
 * ServiceTestCase does. A worker requires the app's vendor/autoload.php, then calls ServiceWorker::boot().
 */
final class ServiceWorker
{
    public static function appRoot(): string
    {
        $appRoot = getenv('EDUFY_TEST_APP');
        if (! is_string($appRoot) || $appRoot === '') {
            throw new RuntimeException('EDUFY_TEST_APP is required');
        }

        return $appRoot;
    }

    /**
     * @param  array<string, string>  $testNamespaces  test namespace prefix ("<Module>\\Tests\\") => tests directory,
     *                                                 autoloaded from sources as the module harness does
     */
    public static function boot(array $testNamespaces = []): Application
    {
        $appRoot = self::appRoot();
        if ($testNamespaces !== []) {
            spl_autoload_register(static function (string $class) use ($testNamespaces): void {
                foreach ($testNamespaces as $prefix => $dir) {
                    if (str_starts_with($class, $prefix)) {
                        $file = rtrim($dir, '/').'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                        if (is_file($file)) {
                            require $file;
                        }

                        return;
                    }
                }
            });
        }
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
        if (is_dir($storage.'/public')) {
            $app->usePublicPath($storage.'/public');
        }
        $config = $app['config'];
        $config->set('filesystems.default', 'testing');
        foreach (['testing' => 'app/testing', 'local' => 'app/private', 'public' => 'app/public'] as $disk => $path) {
            $config->set('filesystems.disks.'.$disk, ['driver' => 'local', 'root' => $storage.'/'.$path, 'throw' => true]);
        }
        $owner = getenv('EDUFY_TEST_DB_OWNER');
        TestResourceGuard::assertSafe($app, [], TestResourceGuard::DEFAULT_DISKS, $withDatabase, is_string($owner) && $owner !== '' ? $owner : null);

        return $app;
    }
}
