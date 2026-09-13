<?php

namespace Identity;

use AzGuard\Contracts\PermissionLayer;
use Identity\Application\Authorization\ExplicitSchoolContextResolver;
use Identity\Contracts\AccountReader;
use Identity\Contracts\SchoolContextResolver;
use Identity\Infrastructure\AccountEloquentReader;
use Identity\Infrastructure\Authorization\MembershipPermissionLayer;
use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: AccountReader::class, concrete: AccountEloquentReader::class);
        $this->app->scoped(abstract: SchoolContextResolver::class, concrete: ExplicitSchoolContextResolver::class);
        $this->app->scoped(abstract: PermissionLayer::class, concrete: MembershipPermissionLayer::class);
    }

    public function boot(): void
    {
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
