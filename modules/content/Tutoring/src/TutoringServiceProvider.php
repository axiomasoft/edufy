<?php

declare(strict_types=1);

namespace Tutoring;

use Illuminate\Support\ServiceProvider;
use Tutoring\Application\Ports\Commerce\EntitlementReader;
use Tutoring\Infrastructure\Unavailable\CommerceEntitlementReader;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
// honest skeleton — no served operations (no wire boundary of its own), foreign ports bound to unavailable adapters.
final class TutoringServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(EntitlementReader::class, CommerceEntitlementReader::class);
    }

    public function boot(): void
    {
        $modulePath = dirname(__DIR__);

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
