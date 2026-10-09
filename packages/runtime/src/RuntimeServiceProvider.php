<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use Edufy\Runtime\Auth\PrincipalGuard;
use Edufy\Runtime\Auth\PrincipalResolver;
use Edufy\Runtime\Auth\UnavailablePrincipalResolver;
use Edufy\Runtime\Http\HealthController;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class RuntimeServiceProvider extends ServiceProvider
{
    /**
     * Service-prefixed defaults: config key => [env override, default with {id}].
     * Applied only when the env variable is not set; service config/ still wins via env.
     */
    public const DEFAULTS = [
        'app.name' => ['APP_NAME', '{id}'],
        'cache.prefix' => ['CACHE_PREFIX', '{id}_cache_'],
        'database.redis.options.prefix' => ['REDIS_PREFIX', '{id}_redis_'],
        'database.connections.pgsql.search_path' => ['DB_SCHEMA', '{id}'],
        'session.cookie' => ['SESSION_COOKIE', '{id}_session'],
        'queue.connections.database.queue' => ['DB_QUEUE', '{id}'],
        'queue.connections.redis.queue' => ['REDIS_QUEUE', '{id}'],
    ];

    public function register(): void
    {
        $id = $this->app->make(ServiceIdentity::class)->id;
        $config = $this->app['config'];
        foreach (self::DEFAULTS as $key => [$env, $value]) {
            $override = getenv($env);
            if ($override === false || $override === '') {
                $config->set($key, str_replace('{id}', $id, $value));
            }
        }
        if (! $this->app->bound(PrincipalResolver::class)) {
            $this->app->singleton(PrincipalResolver::class, UnavailablePrincipalResolver::class);
        }
    }

    public function boot(): void
    {
        Auth::extend('principal', fn ($app): PrincipalGuard => new PrincipalGuard($app->make(PrincipalResolver::class)));
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            // A2.5: services are built without withRouting(), so no RouteServiceProvider loads the compiled cache
            // (route:cache at container start); without this the cached /up and module routes were never registered.
            $this->app->booted(function (): void {
                require $this->app->getCachedRoutesPath();
            });
        } else {
            Route::get('/up', HealthController::class)->name('runtime.health');
        }
    }
}
