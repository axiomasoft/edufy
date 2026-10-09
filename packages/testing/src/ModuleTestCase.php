<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase;

/**
 * Base test case for a module package (modules/<service>/<Module>) on Testbench.
 * The module declares its providers explicitly; nothing is discovered. Database-backed
 * module tests opt in with usesDatabase() and then run only against the guarded
 * run-owned PostgreSQL (TestResourceGuard), never a developer database.
 */
abstract class ModuleTestCase extends TestCase
{
    /** @return list<class-string<ServiceProvider>> */
    abstract protected function moduleProviders(): array;

    /** Opt in to the guarded run-owned PostgreSQL database. */
    protected function usesDatabase(): bool
    {
        return false;
    }

    /** Directory whose storage/framework/testing/runs/<id> holds run-owned storage. */
    protected function testResourceBasePath(): string
    {
        return (string) getcwd();
    }

    /** @return array<string, string> */
    protected function testResourceEnv(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    protected function requiredTestConfig(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        if ($this->usesDatabase()) {
            TestResourceGuard::configure($this->testResourceBasePath(), $this->testResourceEnv());
        }

        parent::setUp();

        if ($this->usesDatabase()) {
            TestResourceGuard::assertSafe($this->app, $this->requiredTestConfig());
        }
    }

    /** @param Application $app */
    protected function getPackageProviders($app): array
    {
        return $this->moduleProviders();
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        if (! $this->usesDatabase()) {
            return;
        }
        $root = TestResourceGuard::storageRoot();
        $app->useStoragePath($root);
        $config = $app['config'];
        $config->set('filesystems.default', 'testing');
        foreach (['testing' => 'app/testing', 'local' => 'app/private', 'public' => 'app/public'] as $disk => $path) {
            $config->set('filesystems.disks.'.$disk, ['driver' => 'local', 'root' => $root.'/'.$path, 'throw' => true]);
        }
    }
}
