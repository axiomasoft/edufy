<?php

declare(strict_types=1);

namespace App\Providers;

use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;

final class AdminBffServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ContractCatalog::class, static fn (): ContractCatalog => new ContractCatalog(
            (string) Env::get('EDUFY_WIRE_CONTRACTS', dirname(base_path(), 2).'/contracts'),
        ));
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__, 2).'/routes/web.php');
    }
}
