<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;

/**
 * Composition root helper for apps/<service>/bootstrap/app.php:
 *   return Edufy\Runtime\Service::configure(basePath: dirname(__DIR__), id: 'government')->create();
 * Providers come only from the app's bootstrap/providers.php (explicit list); no event discovery.
 */
final class Service
{
    public static function configure(string $basePath, string $id): ApplicationBuilder
    {
        FileSecrets::load();
        $identity = new ServiceIdentity($id);
        $app = new Application($basePath);
        $app->instance(ServiceIdentity::class, $identity);

        return (new ApplicationBuilder($app))
            ->withKernels()
            ->withEvents(discover: false)
            ->withCommands()
            ->withProviders([RuntimeServiceProvider::class])
            ->withMiddleware(static function (Middleware $middleware): void {})
            ->withExceptions(static function (Exceptions $exceptions): void {
                $exceptions->shouldRenderJsonWhen(static fn (): bool => true);
                $exceptions->render(static fn (CapabilityUnavailable $e): JsonResponse => new JsonResponse($e->envelope(), 503));
            });
    }
}
