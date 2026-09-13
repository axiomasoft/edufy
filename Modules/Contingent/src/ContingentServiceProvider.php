<?php

namespace Contingent;

use Contingent\Infrastructure\SchoolMembershipEloquentReader;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class ContingentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: SchoolMembershipReader::class, concrete: SchoolMembershipEloquentReader::class);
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
