<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\KernelServiceProvider;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\StateMachine\StateMachineSqlGuard;
use Edufy\Kernel\Tenancy\ScopeDescriptor;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Runtime\Auth\OnlinePrincipalResolver;
use Edufy\Runtime\Auth\PrincipalGuard;
use Edufy\Runtime\Auth\PrincipalResolver;
use Edufy\Runtime\Console\MetricsCommand;
use Edufy\Runtime\Console\ProgressCheckCommand;
use Edufy\Runtime\Database\ConnectionHygiene;
use Edufy\Runtime\Database\ScopeAncestrySqlGuard;
use Edufy\Runtime\Database\Tenancy\DefaultScopeDescriptor;
use Edufy\Runtime\Database\Tenancy\TenantSchoolColumnMetadataCache;
use Edufy\Runtime\Database\Tenancy\TenantSqlGuard;
use Edufy\Runtime\Database\Tenancy\TenantSqlPolicyRegistry;
use Edufy\Runtime\Database\Tenancy\TenantSqlTransaction;
use Edufy\Runtime\Http\HealthController;
use Edufy\Runtime\Http\Middleware\CorrelationId;
use Edufy\Runtime\Http\Middleware\WireDeadline;
use Edufy\Runtime\Http\ReadinessController;
use Edufy\Runtime\Logging\CorrelationContext;
use Edufy\Runtime\Logging\CorrelationProcessor;
use Edufy\Runtime\Logging\JsonFormatter;
use Edufy\Runtime\Logging\RedactionProcessor;
use Edufy\Runtime\Observability\ProgressHeartbeat;
use Edufy\Runtime\StateMachine\NamedStateMachine;
use Edufy\Runtime\Tenancy\EdufyHierarchyContext;
use Edufy\Runtime\Tenancy\EdufyHierarchyExtensionDecoder;
use Edufy\Runtime\Tenancy\EdufyScopedContextResolver;
use Edufy\Runtime\Tenancy\EdufyTenantContextFacility;
use Edufy\Runtime\Unavailable\UnavailableAuditPort;
use Edufy\Runtime\Unavailable\UnavailableEventBus;
use Edufy\Runtime\Unavailable\UnavailableEventRegistry;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleInterruptCommand;
use Illuminate\Console\Scheduling\SchedulePauseCommand;
use Illuminate\Console\Scheduling\ScheduleResumeCommand;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Queue\Console\RestartCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Monolog\Handler\StreamHandler;
use Packman\PackmanServiceProvider;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\ParticipantFactory;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ProfileRef;
use Tenant\Enums\ParticipantStage;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Internal\Facilities\FacilitiesValidator;
use Tenant\Laravel\Queue\QueueRegistry;
use Tenant\Laravel\TenantServiceProvider;
use Throwable;

final class RuntimeServiceProvider extends ServiceProvider
{
    /** True between MigrationsStarted and MigrationsEnded of this application (see registerSqlGuards). */
    private bool $migrating = false;

    /** An asynchronous worker keeps its outer central frame across attempts. */
    private bool $workerAttempt = false;

    /** True when that MigrationsStarted was fired by the framework Migrator (review r2 R-1, see registerSqlGuards). */
    private bool $migratorRun = false;

    /**
     * Service-prefixed defaults: config key => [env override, default with {id}].
     * The env variable, when set, wins; otherwise the service default is applied.
     */
    /** @var array<string, mixed> */
    public const array DEFAULTS = [
        'app.name' => ['APP_NAME', '{id}'],
        'cache.prefix' => ['CACHE_PREFIX', '{id}_cache_'],
        'database.redis.options.prefix' => ['REDIS_PREFIX', '{id}_redis_'],
        // the service's own PostgreSQL schema (service.json db.schema, e.g. public -> public_portal); the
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
        // readiness/metrics read this: a service without a schema (admin BFF) reports process liveness only.
        $config->set('runtime.schema', $schema);
        foreach (self::DEFAULTS as $key => [$env, $value]) {
            $override = getenv($env);
            // The env override is applied explicitly: not every key is read from env by the framework config
            // (database.connections.pgsql.search_path is hard-coded to 'public' there).
            $config->set($key, $override === false || $override === '' ? str_replace(['{id}', '{schema}'], [$id, $schema ?? $id], $value) : $override);
        }
        if ($config->get('cache.serializable_classes') === null) {
            $config->set('cache.serializable_classes', false);
        }
        $this->app->scoped(CorrelationContext::class);
        $this->app->scoped(WireDeadline::class);
        // Structured logs: channel `json` (stderr), the default in production unless LOG_CHANNEL says otherwise.
        $config->set('logging.channels.json', [
            'driver' => 'monolog',
            'level' => getenv('LOG_LEVEL') ?: 'info',
            'handler' => StreamHandler::class,
            'with' => ['stream' => 'php://stderr'],
            'formatter' => JsonFormatter::class,
            'processors' => [CorrelationProcessor::class, RedactionProcessor::class],
        ]);
        if (getenv('LOG_CHANNEL') === false && $this->app->environment('production')) {
            $config->set('logging.default', 'json');
        }
        if ($schema !== null) {
            $config->set('packman.schema.auto_load_migrations', false);
            $this->app->booting(static function ($app): void {
                $app['config']->set('packman.schema.auto_load_migrations', false);
            });

            // The SQL guards below read the kernel registries (owner exemptions, write owners, carrier policies); a
            // service with a schema always has them, whatever its provider list says (registering twice is a no-op).
            $this->app->register(KernelServiceProvider::class);
        }
        if (! $this->app->bound(PrincipalResolver::class)) {
            $this->app->singleton(PrincipalResolver::class, OnlinePrincipalResolver::class);
        }
        // Kernel defaults: kernel ports a use case injects resolve to a named fail-closed adapter
        // instead of a raw BindingResolutionException; a service that binds its own implementation keeps it.
        $this->app->bindIf(EventBus::class, UnavailableEventBus::class);
        $this->app->bindIf(EventRegistry::class, UnavailableEventRegistry::class);
        $this->app->bindIf(AuditPort::class, UnavailableAuditPort::class);
        $this->registerTenancy($id);
        $this->app->bindIf(ScopeDescriptor::class, fn ($app): ScopeDescriptor => new DefaultScopeDescriptor(
            tenant: $app->make(TenantContext::class),
        ));
        // Review F2 / owner decision R2 (2026-10-09): the named state machine is chassis, bound in every service.
        $this->app->scopedIf(StateMachinePort::class, NamedStateMachine::class);
        // Review F1 / owner decision R1 (2026-10-09): the generic SQL guards run in every service with a schema.
        $this->app->singleton(TenantSchoolColumnMetadataCache::class);
        $this->app->singleton(TenantSqlGuard::class);
        $this->app->singleton(TenantSqlPolicyRegistry::class);
        $this->app->scoped(TenantSqlTransaction::class);
        $this->app->singleton(ProgressHeartbeat::class);
    }

    private function registerTenancy(string $id): void
    {
        $this->configureTenantStores($id);
        // Tenant invalidates Laravel's scoped instances on every nested transition.
        // The frame stack must outlive those generations, including its outer frame.
        $resolver = new TenantContextResolver;
        $hierarchy = new EdufyHierarchyContext;
        $this->app->scoped(TenantContext::class, static fn () => $resolver);
        $this->app->alias(TenantContext::class, TenantContextResolver::class);
        $this->app->scoped(EdufyHierarchyContext::class, static fn () => $hierarchy);
        $this->app->singleton(ContextResolver::class, fn () => new EdufyScopedContextResolver($id, $this->app->storagePath()));
        $bindings = (array) $this->app['config']->get('runtime_tenancy', []);
        $extensionType = (string) ($bindings['extension_type'] ?? '');
        $participantId = (string) ($bindings['participant_id'] ?? '');
        $this->app->instance('tenant.services', [[
            'id' => (string) ($bindings['hierarchy_decoder_id'] ?? ''),
            'slot' => "tenant:extension/{$extensionType}/1",
            'spiVersion' => 1,
            'service' => new EdufyHierarchyExtensionDecoder,
            'capabilities' => [],
        ]]);
        $this->app->bind(EdufyTenantContextFacility::class, fn ($app) => new EdufyTenantContextFacility(
            $app->make(TenantContextResolver::class), $app->make(EdufyHierarchyContext::class), $app->make(DatabaseManager::class),
            workerBoundary: $this->workerAttempt && $resolver->depth() === 1 && $resolver->isPlatform(),
        ));
        $this->app->instance('tenant.compose', static function (CompositionBuilder $builder, Container $app) use ($participantId): void {
            $factory = new class($app) implements ParticipantFactory
            {
                public function __construct(private Container $app) {}

                public function create(): Facility
                {
                    return $this->app->make(EdufyTenantContextFacility::class);
                }
            };
            $builder->register(new ParticipantDeclaration($participantId, 1, ParticipantStage::Product,
                [new CapabilityId($participantId)], [], ["{$participantId}/default"], [], [], null, $factory));
        });
        $this->app->singleton(QueueRegistry::class, fn () => $this->queueRegistry());

        $config = $this->app['config'];
        $assertScoped = static function () use ($config): void {
            if ($config->get('tenant.runtime_profile') !== 'laravel-scoped' || $config->get('tenant.facilities.database') !== false) {
                throw new LogicException('edufy_forbids_tenant_database_switching');
            }
        };
        $this->app->beforeResolving(TenantOptions::class, $assertScoped);
        $this->app['events']->listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($event->connectionName !== 'sync') {
                $this->workerAttempt = true;
            }
            ConnectionHygiene::resetAll($this->app->make(DatabaseManager::class));
        });
        $this->app->register(PackmanServiceProvider::class);
        $tenantProvider = $this->app->register(TenantServiceProvider::class);
        $tenantProvider->booting(function () use ($config, $assertScoped): void {
            $assertScoped();
            (new FacilitiesValidator($config, $this->app->make(TenantOptions::class)))->assertValid();
            $this->app->make(TenantRuntime::class);
        });
    }

    private function configureTenantStores(string $id): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/tenant.php', 'tenant');
        $this->mergeConfigFrom(dirname(__DIR__).'/config/runtime-tenancy.php', 'runtime_tenancy');
        $config = $this->app['config'];
        $driver = env('CACHE_STORE', 'array');
        $cache = [
            'driver' => in_array($driver, ['redis', 'array'], true) ? $driver : 'array',
            'connection' => 'cache',
            'lock_connection' => 'default',
        ];
        $central = $config->get('tenant.central_connection');
        $config->set([
            'cache.default' => 'tenant',
            'cache.stores.tenant' => $cache + ['tenant_base_prefix' => "{$id}_t_", 'prefix' => "{$id}_t_"],
            'cache.stores.central' => $cache + ['prefix' => "{$id}_central_"],
            'session.block_store' => 'central',
            'queue.failed.database' => $central,
            'queue.connections.database.driver' => 'database',
            'queue.connections.database.connection' => $central,
            'queue.connections.database.after_commit' => false,
            'queue.connections.sync.after_commit' => false,
        ]);
        if ($config->get('session.driver') === 'redis') {
            if ($config->get('database.redis.session') === null) {
                $source = $config->get('session.connection') ?: 'default';
                $config->set('database.redis.session', $config->get('database.redis.'.$source));
            }
            $sessionStore = (string) $config->get('runtime_tenancy.session_store', 'runtime_session');
            $config->set('session.connection', 'session');
            $config->set('cache.stores.'.$sessionStore, [
                'driver' => 'redis', 'connection' => 'session',
                'prefix' => "{$id}_session_",
            ]);
            $config->set('session.store', $sessionStore);
        }
    }

    private function queueRegistry(): QueueRegistry
    {
        $bindings = (array) $this->app['config']->get('runtime_tenancy', []);
        $key = env('TENANT_QUEUE_SIGNING_KEY');
        if ($key === null && $this->app->environment('testing')) {
            $appKey = $this->app['config']->get('app.key');
            if (is_string($appKey) && $appKey !== '') {
                $key = hash_hmac('sha256', (string) ($bindings['queue_signing_context'] ?? ''), $appKey, true);
            }
        }
        if (! is_string($key) || strlen($key) < 32) {
            throw new LogicException('edufy_tenant_queue_signing_key_required');
        }

        $handlersBinding = (string) ($bindings['queue_handlers_binding'] ?? '');

        return new QueueRegistry(
            namespaces: EdufyScopedContextResolver::namespaces(),
            profiles: [
                'laravel-scoped' => ['version' => 1, 'modes' => ['tenant', 'single', 'central']],
                'single' => ['version' => 1, 'modes' => ['single']],
            ],
            extensions: [EdufyHierarchyExtensionDecoder::type() => ['version' => 1, 'refs' => EdufyHierarchyExtensionDecoder::allowedCamelKeys()]],
            handlers: $this->app->bound($handlersBinding) ? $this->app->make($handlersBinding) : [],
            key: $key,
            centralProfile: new ProfileRef('laravel-scoped', 1),
            centralJobs: $this->app['config']->get('queue.central_jobs', []),
        );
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
        // Laravel normally retains its injected default repository after the tenant generation expires.
        $this->app->scoped('cache.store', static fn ($app) => $app['cache']->store());
        // framework tables (cache, cache_locks, jobs, job_batches, failed_jobs) in every service schema;
        // a service without a schema (admin) gets no migrations at all.
        if ($this->schema($this->app->make(ServiceIdentity::class)->id) !== null) {
            $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');
            $this->registerSqlGuards();
        }
        $this->app['events']->listen(JobAttempted::class, function (JobAttempted $event): void {
            if ($event->connectionName !== 'sync') {
                $this->workerAttempt = false;
            }
        });
        $this->app['events']->listen([Looping::class, JobProcessed::class], function (): void {
            $this->recordProgress('worker', 'queue:work');
        });
        $this->app['events']->listen(CommandFinished::class, function (CommandFinished $event): void {
            if ($event->command === 'schedule:run') {
                $this->recordProgress('scheduler', $event->command, $event->exitCode);
            }
        });
        if ($this->app->runningInConsole()) {
            $this->commands([MetricsCommand::class, ProgressCheckCommand::class]);
            // Laravel constructs these commands before a job frame exists, even for artisan list.
            $this->app['events']->listen(ArtisanStarting::class, function (): void {
                $this->app->loadDeferredProvider(WorkCommand::class);
                $this->app->singleton(RestartCommand::class, static fn ($app) => new RestartCommand($app['cache']->store('central')));
                $this->app->singleton(WorkCommand::class, static fn ($app) => new WorkCommand($app['queue.worker'], $app['cache']->store('central')));
            });
            $this->app->when([ScheduleInterruptCommand::class, SchedulePauseCommand::class, ScheduleResumeCommand::class, ScheduleRunCommand::class])
                ->needs(CacheRepository::class)->give(static fn ($app) => $app['cache']->store('central'));
            $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) => $schedule->useCache('central'));
        }
        if (method_exists(Schedule::class, 'alwaysOnOneServer')) {
            Schedule::alwaysOnOneServer();
        } else {
            // Console routes can add events after boot. Apply the policy just before the schedule runs.
            $this->app['events']->listen(CommandStarting::class, function (CommandStarting $command): void {
                if ($command->command === 'schedule:run') {
                    foreach ($this->app->make(Schedule::class)->events() as $event) {
                        if (! $event instanceof CallbackEvent || $event->description !== null) {
                            $event->onOneServer();
                        }
                    }
                }
            });
        }
        // Services are built without a middleware stack of their own: the correlation id wraps every request, including /up, /ready and the wire routes.
        $kernel = $this->app->make(HttpKernel::class);
        if (method_exists($kernel, 'prependMiddleware')) {
            $kernel->prependMiddleware(CorrelationId::class);
        }
        $deadlineAlias = (string) $this->app['config']->get('runtime_tenancy.wire_deadline_middleware', 'runtime.wire.deadline');
        $this->app['router']->aliasMiddleware($deadlineAlias, WireDeadline::class);
        $this->app['events']->listen(RouteMatched::class, function (RouteMatched $event) use ($deadlineAlias): void {
            if (! $event->request->is('internal/v1/*') || ! $this->app->bound(ContractCatalog::class)) {
                return;
            }
            $catalog = $this->app->make(ContractCatalog::class);
            $owner = $this->app->make(ServiceIdentity::class)->id;
            if (in_array($owner, $catalog->owners(), true)) {
                $operation = $catalog->byPath($owner, $event->request->getPathInfo());
                if ($operation !== null) {
                    $middleware = $deadlineAlias.':'.$operation->timeoutClass;
                    if (! in_array($middleware, $event->route->middleware(), true)) {
                        $event->route->middleware($middleware);
                    }
                }
            }
        });
        $this->app['events']->listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            $this->app->make(WireDeadline::class)->applySqlTimeout($event->connection);
        });
        Auth::extend('principal', fn ($app): PrincipalGuard => new PrincipalGuard($app->make(PrincipalResolver::class)));
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            // services are built without withRouting(), so no RouteServiceProvider loads the compiled cache
            // (route:cache at container start); without this the cached /up and module routes were never registered.
            $this->app->booted(function (): void {
                require $this->app->getCachedRoutesPath();
            });
        } else {
            Route::get('/up', HealthController::class)->name('runtime.health');
            Route::get('/ready', ReadinessController::class)->name('runtime.ready');
        }
    }

    private function recordProgress(string $role, string $command, int $exitCode = 0): void
    {
        if (getenv('EDUFY_PROCESS_ROLE') !== $role) {
            return;
        }

        try {
            $service = $this->app->make(ServiceIdentity::class);
            $this->app->make(ProgressHeartbeat::class)->beat($service->id, $role, $command, $exitCode);
        } catch (Throwable) {
            // A heartbeat write failure leaves the previous signal to age without disrupting the process.
        }
    }

    /**
     * Review F1 / owner decision R1: the generic SQL guards of every service with its own schema, in this order:
     * scope-ancestry lease (owners register their ancestry tables), state-machine status writes (registered
     * subjects), tenant school carrier (owner exemptions, write owners and carrier policies from the kernel
     * registries). Domain rules live in the owning modules; this method names none.
     */
    private function registerSqlGuards(): void
    {
        $this->app->make(TenantSqlWriteOwnerRegistry::class)->register(NamedStateMachine::class, 'writeStatus', 'writeState');
        $this->app['events']->listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $connectionName = $event->connection->getName();
            if ($connectionName !== null) {
                $this->app->make(TenantSchoolColumnMetadataCache::class)->forgetConnection($connectionName);
            }
            $event->connection->beforeExecuting(function (string $sql, array $bindings, Connection $connection): void {
                if (TenantSchoolColumnMetadataCache::isDdl(sql: $sql)) {
                    $connectionName = $connection->getName();
                    $cache = $this->app->make(TenantSchoolColumnMetadataCache::class);
                    if (is_string($connectionName) && $connectionName !== '') {
                        $cache->forgetConnection(connectionName: $connectionName);
                    } else {
                        $cache->flush();
                    }
                }
                // Schema migrations (the migrator login, Migrator events) backfill owner data across schools; the
                // tenant/FSM/ancestry rules govern runtime statements, so they are suspended only while it runs.
                // Review r2 R-1: a migration that throws never fires MigrationsEnded, so a window opened by the
                // Migrator lasts only while a Migrator frame is on the stack; the first statement outside it
                // closes the window and is checked.
                if ($this->migrating) {
                    if (! $this->migratorRun || self::insideMigrator()) {
                        return;
                    }
                    $this->endMigrations();
                }
                /** @var array<int, mixed> $bindings */
                $this->app->make(ScopeAncestrySqlGuard::class)->check(sql: $sql, bindings: $bindings, connection: $connection);
                $this->app->make(StateMachineSqlGuard::class)->check($sql);
                $this->app->make(TenantSqlGuard::class)->check(sql: $sql, bindings: array_values($bindings), connection: $connection);
            });
        });
        $this->app['events']->listen(MigrationsStarted::class, function (): void {
            $this->migrating = true;
            $this->migratorRun = self::insideMigrator();
        });
        $this->app['events']->listen(MigrationsEnded::class, function (): void {
            $this->endMigrations();
        });
    }

    private function endMigrations(): void
    {
        $this->migrating = false;
        $this->migratorRun = false;
        $this->app->make(TenantSchoolColumnMetadataCache::class)->flush();
    }

    private static function insideMigrator(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (isset($frame['class']) && is_a($frame['class'], Migrator::class, true)) {
                return true;
            }
        }

        return false;
    }
}
