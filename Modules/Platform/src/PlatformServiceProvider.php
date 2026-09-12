<?php

namespace Platform;

use Illuminate\Support\ServiceProvider;
use Platform\Presentation\Console\MakeModuleCommand;

final class PlatformServiceProvider extends ServiceProvider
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

        $this->commands(commands: [MakeModuleCommand::class]);
    }
}
