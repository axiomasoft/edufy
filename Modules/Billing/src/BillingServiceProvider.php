<?php

namespace Billing;

use Billing\Infrastructure\Erasure\BillingRetainHandler;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class BillingServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'bil_ledger', handler: BillingRetainHandler::class, models: []);

        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
