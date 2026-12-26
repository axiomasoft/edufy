<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Facade;
use RuntimeException;

/**
 * Test case booting a service application (apps/<service>/bootstrap/app.php — the real composition root with
 * edufy/runtime) on run-owned resources only. Driven by the environment that tools/bin/test sets for one run:
 *
 *   EDUFY_TEST_APP        absolute path of apps/<service> (required)
 *   EDUFY_TEST_PROVIDERS  optional providers file replacing bootstrap/providers.php (module suites: chassis +
 *                         the module + its declared modules of the same service); absent = the whole app
 *   EDUFY_TEST_DATABASE   "guarded" (default): pgsql:5432/edufy_<TEST_RUN_ID>_test via TestResourceGuard;
 *                         "none": no database, every connection attempt fails (unit suites, schema-less services)
 *   EDUFY_TEST_DB_OWNER   service-role mode: owner of the run database when the login is a service LOGIN
 *                         (component suites run as <schema>_runtime); absent = the login must own the database
 *
 * No domain knowledge: modules, schemas and fake drivers are decided by the runner, never here.
 */
abstract class ServiceTestCase extends TestCase
{
    public function createApplication(): Application
    {
        $appPath = self::requiredEnv('EDUFY_TEST_APP');
        $withDatabase = (getenv('EDUFY_TEST_DATABASE') ?: 'guarded') !== 'none';
        TestResourceGuard::configure($appPath, [], $withDatabase);

        if (Postgres\TokenDatabase::isParallel()) {
            Postgres\TokenDatabase::ensureWorkerStorage(TestResourceGuard::storageRoot(), TestResourceGuard::runId());
            if ($withDatabase) {
                $dbHost = getenv('DB_HOST') ?: '';
                $dbPort = getenv('DB_PORT') ?: '5432';
                $dbUser = getenv('DB_USERNAME') ?: '';
                $dbPassword = getenv('DB_PASSWORD') ?: '';
                $schema = getenv('EDUFY_TEST_SCHEMA') ?: null;
                if ($dbHost !== '' && $dbUser !== '') {
                    Postgres\TokenDatabase::ensureWorkerDatabase(
                        host: $dbHost,
                        port: $dbPort,
                        user: $dbUser,
                        password: $dbPassword,
                        database: TestResourceGuard::databaseName(),
                        marker: Postgres\TokenDatabase::expectedRunMarker(),
                        schema: $schema !== '' ? $schema : null,
                    );
                }
            }
        }

        /** @var Application $app */
        $app = require $appPath.'/bootstrap/app.php';
        // Never read the app's .env (a developer's DSN/keys): the environment file is an empty one in the run storage.
        $envDir = TestResourceGuard::storageRoot().'/env';
        if (! is_dir($envDir)) {
            mkdir($envDir, 0o700, true);
        }
        touch($envDir.'/.env');
        $app->useEnvironmentPath($envDir);
        $app->loadEnvironmentFrom('.env');
        $providers = getenv('EDUFY_TEST_PROVIDERS');
        if (is_string($providers) && $providers !== '') {
            if (! is_file($providers)) {
                throw new RuntimeException("EDUFY_TEST_PROVIDERS does not exist: {$providers}");
            }
            // The composition root registered bootstrap/providers.php; the module suite narrows it (no module of
            // the service outside the declared closure is registered).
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
        TestResourceGuard::assertSafe($app, [], TestResourceGuard::DEFAULT_DISKS, $withDatabase,
            is_string($owner) && $owner !== '' ? $owner : null);
        self::writeTrace($app, $storage);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        // P-3: the chassis wire guard refuses requests inside a transaction. RefreshDatabase wraps every test in one;
        // record that wrapper level per connection so only transactions opened by the code under test count.
        $baseline = [];
        foreach ($this->app['db']->getConnections() as $name => $connection) {
            $baseline[$name] = $connection->transactionLevel();
        }
        $this->app->instance('edufy.wire.transaction_baseline', $baseline);
        $this->runSetUpHooks();
        // Registered after the traits' own callbacks (RefreshDatabase rolls back first): close every PDO the test
        // opened, so a run never holds more sessions than one test needs (service LOGINs have connection caps).
        $this->beforeApplicationDestroyed(function (): void {
            foreach ($this->app['db']->getConnections() as $connection) {
                $connection->disconnect();
            }
        });
    }

    /**
     * Runner-registered doubles (tools/bin/test module harness): each hook gets the test's composition facts and may
     * return a cleanup run when the application is destroyed. The package itself names no owned object.
     *
     * @var list<callable(array{service: string, uses: array<string, string>, groups: list<string>, database: bool}): ?callable>
     */
    public static array $setUpHooks = [];

    private function runSetUpHooks(): void
    {
        $facts = ['service' => basename(self::requiredEnv('EDUFY_TEST_APP')), 'uses' => class_uses_recursive($this),
            'groups' => $this->groups(), 'database' => (getenv('EDUFY_TEST_DATABASE') ?: 'guarded') !== 'none'];
        foreach (self::$setUpHooks as $hook) {
            $cleanup = $hook($facts);
            if ($cleanup !== null) {
                $this->beforeApplicationDestroyed($cleanup);
            }
        }
    }

    protected function tearDown(): void
    {
        // DatabaseMigrations rolls the schema back after its test (a failing down() can leave it half-dropped); the next
        // RefreshDatabase test must rebuild it instead of trusting the process-wide "already migrated" flag. In finally:
        // when the rollback itself throws, the flag must still be reset (carrier tables vanished for later tests).
        try {
            parent::tearDown();
        } finally {
            Model::unsetConnectionResolver();
            Model::unsetEventDispatcher();
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
            Container::setInstance(null);
            if (in_array(DatabaseMigrations::class, class_uses_recursive($this), true)) {
                RefreshDatabaseState::$migrated = false;
            }
        }
    }

    /** What this run actually composed, for the runner's trace (tools/bin/test reads it before cleanup). */
    private static function writeTrace(Application $app, string $storage): void
    {
        $file = $storage.'/trace/application.json';
        if (is_file($file)) {
            return;
        }
        $connection = $app['config']->get('database.connections.'.$app['config']->get('database.default'), []);
        $trace = [
            'service' => basename($app->basePath()),
            'providers' => array_keys($app->getLoadedProviders()),
            'composition' => (getenv('EDUFY_TEST_PROVIDERS') ?: '') !== '' ? 'narrowed' : 'whole application',
            'database' => ['host' => $connection['host'] ?? null, 'port' => $connection['port'] ?? null,
                'database' => $connection['database'] ?? null, 'username' => $connection['username'] ?? null,
                'search_path' => $connection['search_path'] ?? null],
            'drivers' => ['cache' => $app['config']->get('cache.default'), 'queue' => $app['config']->get('queue.default'),
                'session' => $app['config']->get('session.driver'), 'mail' => $app['config']->get('mail.default'),
                'filesystem' => $app['config']->get('filesystems.default')],
        ];
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0o700, true);
        }
        file_put_contents($file, json_encode($trace, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function requiredEnv(string $name): string
    {
        $value = getenv($name);
        if (! is_string($value) || $value === '') {
            throw new RuntimeException("{$name} is not set: run the suite through tools/bin/test.");
        }

        return $value;
    }
}
