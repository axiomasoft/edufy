<?php

namespace ContentStudio;

use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class ContentStudioServiceProvider extends ServiceProvider
{
    public function register(): void
    {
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
