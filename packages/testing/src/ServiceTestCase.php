<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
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
        $this->installCanonicalReferenceDouble();
        // Registered after the traits' own callbacks (RefreshDatabase rolls back first): close every PDO the test
        // opened, so a run never holds more sessions than one test needs (service LOGINs have connection caps).
        $this->beforeApplicationDestroyed(function (): void {
            foreach ($this->app['db']->getConnections() as $connection) {
                $connection->disconnect();
            }
        });
    }

    /**
     * K1 triggers call identity.assert_canonical_reference_v1, which is identity-owned: a module suite of another
     * service gets the one shared accept-all double (CanonicalReferenceDouble) instead of the real owner function
     * (it denies a module test LOGIN). Not for identity itself, database-less suites or a
     * test in group 'k1-real' (it asserts the real owner function that tools/bin/test installed).
     */
    private function installCanonicalReferenceDouble(): void
    {
        $uses = class_uses_recursive($this);
        $database = array_intersect([RefreshDatabase::class, DatabaseTransactions::class, DatabaseMigrations::class, DatabaseTruncation::class], $uses);
        if ($database === [] || (getenv('EDUFY_TEST_DATABASE') ?: 'guarded') === 'none'
            || basename(self::requiredEnv('EDUFY_TEST_APP')) === 'identity' || in_array('k1-real', $this->groups(), true)) {

            return;
        }
        // A present real function (tools/bin/db) never leaks away: inside the test transaction the replacement is rolled
        // back; outside one (DatabaseMigrations, owner fixtures) its definition is restored when the test ends.
        $real = CanonicalReferenceDouble::missing() || DB::transactionLevel() > 0 ? null : CanonicalReferenceDouble::definition();
        CanonicalReferenceDouble::accept();
        if ($real !== null) {
            $this->beforeApplicationDestroyed(fn () => DB::unprepared($real));
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // DatabaseMigrations rolls the schema back after its test (a failing down() can leave it half-dropped); the next
        // RefreshDatabase test must rebuild it instead of trusting the process-wide "already migrated" flag.
        if (in_array(DatabaseMigrations::class, class_uses_recursive($this), true)) {
            RefreshDatabaseState::$migrated = false;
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
