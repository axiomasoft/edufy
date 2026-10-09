<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Runtime\Auth\PrincipalGuard;
use Edufy\Runtime\Auth\PrincipalResolver;
use Edufy\Runtime\Auth\UnavailablePrincipalResolver;
use Edufy\Runtime\Database\ConnectionHygiene;
use Edufy\Runtime\Http\HealthController;
use Edufy\Runtime\Unavailable\UnavailableAuditPort;
use Edufy\Runtime\Unavailable\UnavailableEventBus;
use Edufy\Runtime\Unavailable\UnavailableEventRegistry;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class RuntimeServiceProvider extends ServiceProvider
{
    /**
     * Service-prefixed defaults: config key => [env override, default with {id}].
     * The env variable, when set, wins; otherwise the service default is applied.
     */
    public const DEFAULTS = [
        'app.name' => ['APP_NAME', '{id}'],
        'cache.prefix' => ['CACHE_PREFIX', '{id}_cache_'],
        'database.redis.options.prefix' => ['REDIS_PREFIX', '{id}_redis_'],
        // A3.1: the service's own PostgreSQL schema (service.json db.schema, e.g. public -> public_portal); the
        // migrations table and the framework tables (cache, jobs, ...) live there too.
        'database.connections.pgsql.search_path' => ['DB_SCHEMA', '{schema}'],
        'session.cookie' => ['SESSION_COOKIE', '{id}_session'],
        'queue.connections.database.queue' => ['DB_QUEUE', '{id}'],
        'queue.connections.redis.queue' => ['REDIS_QUEUE', '{id}'],
    ];

    public function register(): void
    {
        $id = $this->app->make(ServiceIdentity::class)->id;
        $config = $this->app['config'];
        $schema = $this->schema($id);
        foreach (self::DEFAULTS as $key => [$env, $value]) {
            $override = getenv($env);
            // The env override is applied explicitly: not every key is read from env by the framework config
            // (database.connections.pgsql.search_path is hard-coded to 'public' there).
            $config->set($key, $override === false || $override === '' ? str_replace(['{id}', '{schema}'], [$id, $schema ?? $id], $value) : $override);
        }
        if (! $this->app->bound(PrincipalResolver::class)) {
            $this->app->singleton(PrincipalResolver::class, UnavailablePrincipalResolver::class);
        }
        // Review F2 (interim until B1.1): kernel ports a use case injects resolve to a named fail-closed adapter
        // instead of a raw BindingResolutionException; a service that binds its own implementation keeps it.
        $this->app->bindIf(EventBus::class, UnavailableEventBus::class);
        $this->app->bindIf(EventRegistry::class, UnavailableEventRegistry::class);
        $this->app->bindIf(AuditPort::class, UnavailableAuditPort::class);
    }

    /**
     * Schema of the service from service.json (db.schema); null for a service without a schema (admin BFF).
     * Without service.json (package tests) the service id is used.
     */
    private function schema(string $id): ?string
    {
        $file = $this->app->basePath('service.json');
        if (! is_file($file)) {
            return $id;
        }
        $manifest = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        $schema = is_array($manifest) && is_array($manifest['db'] ?? null) ? ($manifest['db']['schema'] ?? null) : $id;

        return is_string($schema) && $schema !== '' ? $schema : null;
    }

    public function boot(): void
    {
        // A3.1: framework tables (cache, cache_locks, jobs, job_batches, failed_jobs) in every service schema;
        // a service without a schema (admin) gets no migrations at all.
        if ($this->schema($this->app->make(ServiceIdentity::class)->id) !== null) {
            $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');
        }
        // A3.2: every queued job starts on a clean PostgreSQL session (no settings/advisory locks of the previous job).
        $this->app['events']->listen(JobProcessing::class, function (): void {
            ConnectionHygiene::resetAll($this->app->make(DatabaseManager::class));
        });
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
