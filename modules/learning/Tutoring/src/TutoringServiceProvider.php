<?php

declare(strict_types=1);

namespace Tutoring;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\ServiceProvider;
use Tutoring\Application\Ports\Ai\TutorSessions;
use Tutoring\Application\Ports\Commerce\EntitlementReader;
use Tutoring\Application\Ports\Content\LibraryReader;
use Tutoring\Application\Ports\Identity\AccountReader;
use Tutoring\Infrastructure\Unavailable\AiTutorSessions;
use Tutoring\Infrastructure\Unavailable\CommerceEntitlementReader;
use Tutoring\Infrastructure\Unavailable\ContentLibraryReader;
use Tutoring\Infrastructure\Unavailable\IdentityAccountReader;
use Tutoring\Presentation\Internal\CapabilityHandlers;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
// C3.2: honest skeleton — capability discovery served, product operations not_implemented, foreign ports bound to unavailable adapters.
final class TutoringServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AccountReader::class, IdentityAccountReader::class);
        $this->app->bind(EntitlementReader::class, CommerceEntitlementReader::class);
        $this->app->bind(LibraryReader::class, ContentLibraryReader::class);
        $this->app->bind(TutorSessions::class, AiTutorSessions::class);
        $this->registerWire();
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

    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/wire.php', 'learning.wire');
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = new ContractCatalog($this->contractsDir());
            $handlers = new HandlerRegistry($catalog, 'learning');
            $handlers->bind('learning.capabilities.discover', fn ($r) => $this->app->make(CapabilityHandlers::class)->discover($r));
            $entries = config('learning.wire.credentials');

            return new WireKernel(
                catalog: $catalog,
                owner: 'learning',
                credentials: new CredentialStore('learning', is_array($entries) ? $entries : [], $this->app->environment('production')),
                handlers: $handlers,
                registry: new InMemoryIdempotencyRegistry,
            );
        });
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 4).'/contracts';
    }
}
