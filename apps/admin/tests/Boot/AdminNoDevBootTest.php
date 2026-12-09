<?php

declare(strict_types=1);

namespace Tests\Boot;

use App\Providers\AdminBffServiceProvider;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use PHPUnit\Framework\TestCase;

final class AdminNoDevBootTest extends TestCase
{
    protected function tearDown(): void
    {
        HandleExceptions::flushState($this);
        parent::tearDown();
    }

    public function test_admin_boots_with_its_production_dependencies_and_registered_routes(): void
    {
        $appPath = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($appPath.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('src/', $composer['autoload']['psr-4']['App\\']);
        foreach (['edufy/wire', 'axiomasoft/packman-panels', 'axiomasoft/packman-schema'] as $package) {
            self::assertArrayHasKey($package, $composer['require']);
            self::assertTrue(InstalledVersions::isInstalled($package, includeDevRequirements: false), $package);
        }

        $app = require $appPath.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        self::assertInstanceOf(AdminBffServiceProvider::class, $app->getProvider(AdminBffServiceProvider::class));
        $operations = [];
        foreach ($app['router']->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'admin-api/v1/')) {
                $operations[] = $route->getAction('admin_operation')[0];
            }
        }
        self::assertContains('moderation.queue.list', $operations);
        self::assertContains('ai.controllm.reconciliations.resolve', $operations);

        $manifest = json_decode((string) file_get_contents($appPath.'/service.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing($manifest['consumes']['http'], array_values(array_unique([
            ...$operations, 'identity.principals.exchange', 'identity.principals.validate',
            'identity.global_grants.evaluate', 'government.jurisdictions.read',
        ])));
    }
}
