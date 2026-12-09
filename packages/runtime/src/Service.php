<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use Edufy\Runtime\Http\TenantHttpKernelBoundary;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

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
        $app = new class($basePath) extends Application
        {
            public function handleRequest(Request $request): void
            {
                $this->instance('request', $request);
                Facade::clearResolvedInstance('request');
                $this->make(Kernel::class)->bootstrap();
                $this->make(TenantHttpKernelBoundary::class)->send($request);
            }
        };
        $app->instance(ServiceIdentity::class, $identity);

        return (new ApplicationBuilder($app))
            ->withKernels()
            ->withEvents(discover: false)
            ->withCommands()
            ->withProviders([RuntimeServiceProvider::class])
            ->withMiddleware(static function (Middleware $middleware): void {
                $proxies = self::parseTrustedProxies(getenv('TRUSTED_PROXY'));
                if ($proxies === null) {
                    Request::setTrustedProxies([], 0);
                    $middleware->remove(TrustProxies::class);

                    return;
                }

                $middleware->trustProxies(at: $proxies, headers: Request::HEADER_X_FORWARDED_FOR
                    | Request::HEADER_X_FORWARDED_HOST
                    | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PROTO);
            })
            ->withExceptions(static function (Exceptions $exceptions): void {
                $exceptions->shouldRenderJsonWhen(static fn (): bool => true);
                $exceptions->render(static fn (CapabilityUnavailable $e): JsonResponse => new JsonResponse($e->envelope(), 503));
            });
    }

    /** @return list<string>|null */
    public static function parseTrustedProxies(string|false $raw): ?array
    {
        $value = trim((string) $raw);

        return match (strtolower($value)) {
            'local' => ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1', 'fc00::/7'],
            '', 'none', 'off', 'false' => null,
            default => array_values(array_filter(array_map('trim', explode(',', $value)), static function (string $entry): bool {
                // Laravel treats the special value REMOTE_ADDR as the current caller, so accept only IPs and CIDRs.
                [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);

                return filter_var($ip, FILTER_VALIDATE_IP) !== false
                    && ($prefix === null || (ctype_digit($prefix) && (int) $prefix <= (str_contains($ip, ':') ? 128 : 32)));
            })) ?: null,
        };
    }
}
