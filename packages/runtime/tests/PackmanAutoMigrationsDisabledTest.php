<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Runtime\Service;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\TestCase;

final class PackmanAutoMigrationsDisabledTest extends TestCase
{
    use BootsRuntimeApp;

    public function test_owner_disables_packman_at_registration_and_again_before_providers_boot(): void
    {
        $app = $this->fixture('commerce', 'commerce');
        $app->afterBootstrapping(RegisterProviders::class, static function (Application $app): void {
            self::assertFalse($app['config']->get('packman.schema.auto_load_migrations'));
            $app['config']->set('packman.schema.auto_load_migrations', true);
            $app->register(PackmanMigrationFixtureProvider::class);
        });
        $app->make(Kernel::class)->bootstrap();

        self::assertFalse($app['config']->get('packman.schema.auto_load_migrations'));
        self::assertSame([dirname(__DIR__).'/database/migrations'], $app->make('migrator')->paths());
    }

    public function test_bff_leaves_packman_config_and_migration_paths_to_its_providers(): void
    {
        $app = $this->fixture('admin', null);
        $app->afterBootstrapping(RegisterProviders::class, static function (Application $app): void {
            $app->register(PackmanMigrationFixtureProvider::class);
        });
        $app->make(Kernel::class)->bootstrap();

        self::assertFalse($app['config']->has('packman.schema.auto_load_migrations'));
        self::assertSame([$this->base.'/package-migrations'], $app->make('migrator')->paths());
    }

    private function fixture(string $id, ?string $schema): Application
    {
        file_put_contents($this->base.'/service.json', json_encode(['db' => ['schema' => $schema]], JSON_THROW_ON_ERROR));
        mkdir($this->base.'/package-migrations');

        return Service::configure(basePath: $this->base, id: $id)->create();
    }
}

final class PackmanMigrationFixtureProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app['config']->get('packman.schema.auto_load_migrations', true) === true) {
            $this->loadMigrationsFrom($this->app->basePath('package-migrations'));
        }
    }
}
