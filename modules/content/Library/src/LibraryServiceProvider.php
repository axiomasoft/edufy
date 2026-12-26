<?php

declare(strict_types=1);

namespace Library;

use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class LibraryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bindIf(Contracts\CorpusReleasePort::class, Infrastructure\Unavailable\Domain\UnavailableCorpusRelease::class);
        $this->app->scoped(Application\ResolveCorpusRelease::class, Application\ResolveCorpusRelease::class);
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
