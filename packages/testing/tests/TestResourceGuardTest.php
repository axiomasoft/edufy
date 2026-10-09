<?php

declare(strict_types=1);

namespace Edufy\Testing\Tests;

use Edufy\Testing\ModuleTestProcess;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TestResourceGuardTest extends TestCase
{
    private string $base;

    private string $runId;

    private array $saved = [];

    protected function setUp(): void
    {
        $this->runId = (string) getenv('TEST_RUN_ID');
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $this->runId) !== 1) {
            self::fail('TEST_RUN_ID is required for guard tests.');
        }
        $this->base = sys_get_temp_dir().'/edufy-testing-'.$this->runId.'-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/bootstrap/cache', 0o755, true);
        foreach (['APP_ENV', 'DB_CONNECTION', 'DB_DATABASE', 'LARAVEL_STORAGE_PATH', 'CACHE_PREFIX', 'DB_URL', 'TEST_QUEUE_MODE', 'MESSENGER_DRIVER'] as $key) {
            $this->saved[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            $value === false ? putenv($key) : putenv("{$key}={$value}");
            unset($_ENV[$key], $_SERVER[$key]);
        }
        putenv('TEST_RUN_ID='.$this->runId);
        exec('rm -rf '.escapeshellarg($this->base));
    }

    public function test_run_id_is_required_and_validated(): void
    {
        putenv('TEST_RUN_ID=Bad-Id');
        try {
            TestResourceGuard::runId();
            self::fail('invalid run id accepted');
        } catch (RuntimeException) {
        }
        putenv('TEST_RUN_ID='.$this->runId);
        self::assertSame('edufy_'.$this->runId.'_test', TestResourceGuard::databaseName());
    }

    public function test_configure_pins_run_owned_environment(): void
    {
        TestResourceGuard::configure($this->base, ['MESSENGER_DRIVER' => 'fake']);
        $root = realpath($this->base).'/storage/framework/testing/runs/'.$this->runId;
        self::assertSame($root, TestResourceGuard::storageRoot());
        self::assertSame('testing', getenv('APP_ENV'));
        self::assertSame('pgsql', getenv('DB_CONNECTION'));
        self::assertSame('edufy_'.$this->runId.'_test', getenv('DB_DATABASE'));
        self::assertSame($root, $_ENV['LARAVEL_STORAGE_PATH']);
        self::assertSame('edufy_'.$this->runId.'_cache_', getenv('CACHE_PREFIX'));
        self::assertSame('fake', getenv('MESSENGER_DRIVER'));
    }

    public function test_configure_refuses_cached_config_and_db_url(): void
    {
        putenv('DB_URL=pgsql://dev/db');
        try {
            TestResourceGuard::configure($this->base);
            self::fail('DB_URL accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('DB_URL', $e->getMessage());
        }
        putenv('DB_URL');
        touch($this->base.'/bootstrap/cache/config.php');
        $this->expectException(RuntimeException::class);
        TestResourceGuard::configure($this->base);
    }

    public function test_configure_rejects_unknown_queue_mode(): void
    {
        putenv('TEST_QUEUE_MODE=redis');
        $this->expectException(RuntimeException::class);
        TestResourceGuard::configure($this->base);
    }

    public function test_assert_safe_fails_closed_on_non_test_application(): void
    {
        TestResourceGuard::useBasePath($this->base);
        $app = new Application($this->base);
        $app->instance('config', new Repository(['app' => ['env' => 'local'], 'database' => ['default' => 'pgsql']]));
        $app->detectEnvironment(static fn (): string => 'local');
        $this->expectException(RuntimeException::class);
        TestResourceGuard::assertSafe($app);
    }

    public function test_assert_storage_requires_owned_marker(): void
    {
        TestResourceGuard::useBasePath($this->base);
        $root = TestResourceGuard::storageRoot();
        mkdir($root, 0o755, true);
        $app = new Application($this->base);
        $app->useStoragePath($root);
        try {
            TestResourceGuard::assertStorage($app);
            self::fail('missing marker accepted');
        } catch (RuntimeException) {
        }
        file_put_contents($root.'/.edufy-test-run', $this->runId."\n");
        TestResourceGuard::assertStorage($app);
        file_put_contents($root.'/.edufy-test-run', "other\n");
        $this->expectException(RuntimeException::class);
        TestResourceGuard::assertStorage($app);
    }

    public function test_database_identity_requires_owner_and_marker(): void
    {
        $valid = (object) ['current_role' => 'edufy_fixture', 'session_role' => 'edufy_fixture', 'can_login' => true,
            'database_owner' => 'edufy_fixture', 'ownership_marker' => 'edufy-test-run:'.$this->runId];
        TestResourceGuard::assertDatabaseIdentity($valid, 'edufy_fixture');
        foreach (['current_role' => 'postgres', 'session_role' => 'postgres', 'can_login' => false, 'database_owner' => 'postgres', 'ownership_marker' => 'edufy-test-run:other'] as $field => $bad) {
            $actual = clone $valid;
            $actual->{$field} = $bad;
            try {
                TestResourceGuard::assertDatabaseIdentity($actual, 'edufy_fixture');
                self::fail("accepted bad {$field}");
            } catch (RuntimeException) {
            }
        }
        $this->expectException(RuntimeException::class);
        TestResourceGuard::assertDatabaseIdentity($valid, '');
    }

    public function test_service_role_identity_requires_a_non_owner_non_superuser_login(): void
    {
        $valid = (object) ['current_role' => 'school_runtime', 'session_role' => 'school_runtime', 'can_login' => true,
            'superuser' => false, 'database_owner' => 'edufy_admin', 'ownership_marker' => 'edufy-test-run:'.$this->runId];
        TestResourceGuard::assertDatabaseIdentity($valid, 'school_runtime', 'edufy_admin');
        foreach (['superuser' => true, 'database_owner' => 'postgres', 'ownership_marker' => 'edufy-test-run:other', 'session_role' => 'edufy_admin'] as $field => $bad) {
            $actual = clone $valid;
            $actual->{$field} = $bad;
            try {
                TestResourceGuard::assertDatabaseIdentity($actual, 'school_runtime', 'edufy_admin');
                self::fail("service-role mode accepted bad {$field}");
            } catch (RuntimeException) {
            }
        }
        $owner = clone $valid;
        $owner->current_role = $owner->session_role = $owner->database_owner = 'edufy_admin';
        $this->expectException(RuntimeException::class);
        TestResourceGuard::assertDatabaseIdentity($owner, 'edufy_admin', 'edufy_admin');
    }

    public function test_configure_without_database_disables_the_host_and_pins_bootstrap_caches(): void
    {
        foreach (['DB_HOST', 'APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE', 'APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'] as $key) {
            $this->saved[$key] = getenv($key);
        }
        TestResourceGuard::configure($this->base, [], false);
        self::assertSame(TestResourceGuard::DISABLED_DB_HOST, getenv('DB_HOST'));
        self::assertSame(TestResourceGuard::DISABLED_DB_PORT, getenv('DB_PORT'));
        self::assertSame(TestResourceGuard::storageRoot().'/bootstrap/cache/services.php', getenv('APP_SERVICES_CACHE'));
        self::assertSame(TestResourceGuard::storageRoot().'/bootstrap/cache/config.php', getenv('APP_CONFIG_CACHE'));
    }

    public function test_module_test_process_returns_child_exit_code(): void
    {
        $code = ModuleTestProcess::run([PHP_BINARY, '-r', 'fwrite(STDOUT, "out"); fwrite(STDERR, "err"); exit(3);'], $this->base, $this->base.'/o.log', $this->base.'/e.log');
        self::assertSame(3, $code);
        self::assertSame('out', file_get_contents($this->base.'/o.log'));
        self::assertSame('err', file_get_contents($this->base.'/e.log'));
    }
}
