<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Providers;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Support\ModulePath;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Outbox\DeadLetter;
use Edufy\Outbox\InboxDeduplicator as CarrierInbox;
use Edufy\Outbox\Relay;
use Edufy\Runtime\Database\Tenancy\TenantSchoolColumnMetadataCache;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use JsonException;
use Platform\Application\Events\EventRegistryReader;
use Platform\Application\Events\PublishDomainEvent;
use Platform\Application\Lifecycle\QualifiedLifecycleCascade;
use Platform\Application\Lifecycle\ResolveEffectiveRetention;
use Platform\Application\Registry\ModuleRegistryReader;
use Platform\Application\Settings\SettingsCatalogCompatibility;
use Platform\Application\Settings\SettingsResolver;
use Platform\Contracts\AccountRetentionClock;
use Platform\Contracts\AuditReadFeed;
use Platform\Contracts\AuditRetention;
use Platform\Contracts\CarrierInventory;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureReviewSource;
use Platform\Contracts\LifecycleAuthorityPort;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\ModuleCatalog;
use Platform\Contracts\PartitionRetentionPort;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\RetentionHoldFacts;
use Platform\Contracts\ScopeLevelRegistry;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Infrastructure\Audit\AuditReadRepository;
use Platform\Infrastructure\Audit\AuditRepository;
use Platform\Infrastructure\Erasure\AuditLogRetainHandler;
use Platform\Infrastructure\Erasure\ErasureReviewReader;
use Platform\Infrastructure\Erasure\RegistryBinding;
use Platform\Infrastructure\Lifecycle\CarrierReconciler;
use Platform\Infrastructure\Lifecycle\CommunicationsRetentionGuard;
use Platform\Infrastructure\Lifecycle\LocalAccountRetentionClock;
use Platform\Infrastructure\Lifecycle\LocalLifecycleSchoolDirectory;
use Platform\Infrastructure\Lifecycle\PartitionRetentionRepository;
use Platform\Infrastructure\Lifecycle\RegistryImpl;
use Platform\Infrastructure\Outbox\OutboxRelay;
use Platform\Infrastructure\Settings\CachedSettingsRepository;
use Platform\Infrastructure\Settings\EloquentScopeLevelRegistry;
use Platform\Infrastructure\Tenancy\PlatformTenantSqlCarrierRule;
use Platform\Infrastructure\Tenancy\PlatformTenantSqlExemption;
use Platform\Infrastructure\Unavailable\Domain\UnavailableLifecycleAuthority;
use Platform\Presentation\Console\CatalogSyncCommand;
use Platform\Presentation\Console\MakeModuleCommand;
use Platform\Presentation\Console\RelaySweepCommand;
use Platform\Presentation\Console\RetentionPurgeCommand;
use Platform\Presentation\Console\RunErasureCommand;
use Platform\Presentation\Console\TranscriptCleanupGrantCommand;
use Platform\Presentation\Internal\ErasureReviewHandlers;
use Platform\Presentation\Internal\PlatformHandlers;
use Platform\Presentation\Internal\PolicyIntentHandlers;
use Platform\Presentation\Internal\SubjectErasureAuthorizeHandler;
use Platform\Presentation\Internal\TenantsHandlers;
use Platform\Presentation\Internal\TranscriptCleanupHandler;
use RuntimeException;

abstract class PlatformServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CarrierInventory::class, CarrierReconciler::class);
        $this->app->bind(AuditRetention::class, AuditLogRetainHandler::class);
        $this->app->bindIf(LifecycleAuthorityPort::class, UnavailableLifecycleAuthority::class);
        $this->app->scoped(QualifiedLifecycleCascade::class, QualifiedLifecycleCascade::class);
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/settings.php', 'settings');
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/wire.php', 'platform.wire');
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/transcript-cleanup.php', 'platform.transcript_cleanup');
        $this->app->singleton(ContractCatalog::class, fn (): ContractCatalog => new ContractCatalog($this->contractsDir()));
        $this->app->singleton(CredentialStore::class, function (): CredentialStore {
            $configured = config('platform.wire.credentials');
            $entries = is_array($configured) ? $configured : [];
            $erasureHash = getenv('PLATFORM_COMMUNITY_SUBJECT_ERASURE_CREDENTIAL_SHA256');
            if (is_string($erasureHash) && preg_match('/\A[0-9a-f]{64}\z/', $erasureHash) === 1) {
                $entries[] = [
                    'caller' => 'community',
                    'sha256' => $erasureHash,
                    'operations' => ['platform.subject_erasure.authorize'],
                ];
            }

            return new CredentialStore('platform', $entries, $this->app->environment('production'));
        });
        $this->app->singleton(IdempotencyRegistry::class, fn () => new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: 'platform_wire_commands', owner: 'platform',
        ));
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = $this->app->make(ContractCatalog::class);
            $handlers = new HandlerRegistry($catalog, 'platform');
            $handlers->bind('platform.tenants.read', fn ($request) => $this->app->make(TenantsHandlers::class)->read($request));
            $handlers->bind('platform.transcript_cleanup.authorize', fn ($request) => $this->app->make(TranscriptCleanupHandler::class)->current($request));
            $handlers->bind('platform.subject_erasure.authorize', fn ($request) => $this->app->make(SubjectErasureAuthorizeHandler::class)->authorize($request));
            $handlers->bind('platform.lifecycle_school_directory.read', fn ($request) => $this->app->make(TenantsHandlers::class)
                ->acknowledgedSchools($request, $this->app->make(LocalLifecycleSchoolDirectory::class)));
            $intents = fn (): PolicyIntentHandlers => $this->app->make(PolicyIntentHandlers::class);
            $handlers->bind('platform.policy_intents.acquire', fn ($request) => $intents()->acquire($request),
                fn ($request) => $intents()->authorize($request),
                fn ($request, $hash, $binding) => $intents()->prepareAcquire($request, $hash, $binding),
                fn ($request) => $intents()->authorize($request));
            $handlers->bind('platform.policy_intents.read', fn ($request) => $intents()->read($request));
            $handler = fn (): PlatformHandlers => $this->app->make(PlatformHandlers::class);
            $handlers->bind('platform.erasure_review_source.requests', fn ($request) => $this->app->make(ErasureReviewHandlers::class)->requests($request));
            $handlers->bind('platform.settings.snapshot', fn ($request) => $handler()->snapshot($request));
            $handlers->bind('platform.settings.snapshot_v2', fn ($request) => $handler()->snapshotV2($request));
            $handlers->bind('platform.scope_level_registry.active_levels_for', fn ($request) => $handler()->activeLevels($request));
            $handlers->bind('platform.audit_read_feed.for_action', fn ($request) => $handler()->auditForAction($request));
            $handlers->bind('platform.lifecycle.submit', fn ($request) => $handler()->submit($request), static fn ($r): string => 'service:'.$r->caller->service);
            $handlers->bind('platform.lifecycle.status', fn ($request) => $handler()->status($request));
            $handlers->bind('platform.lifecycle.ack', fn ($request) => $handler()->ack($request), static fn ($r): string => 'service:'.$r->caller->service);

            return new WireKernel(
                catalog: $catalog,
                owner: 'platform',
                credentials: $this->app->make(CredentialStore::class),
                handlers: $handlers,
                registry: $this->app->make(IdempotencyRegistry::class),
            );
        });
        $this->app->singleton(DataLifecycleRegistry::class, RegistryImpl::class);
        $this->app->singleton(RetentionHoldFacts::class, CommunicationsRetentionGuard::class);
        $this->app->scoped(RetentionDays::class, ResolveEffectiveRetention::class);
        $this->app->scoped(PartitionRetentionPort::class, PartitionRetentionRepository::class);
        $this->app->scoped(AccountRetentionClock::class, LocalAccountRetentionClock::class);
        $this->app->scoped(LifecycleSchoolDirectory::class, LocalLifecycleSchoolDirectory::class);
        $this->app->scoped(abstract: SettingsPort::class, concrete: SettingsResolver::class);
        // A platform update must invalidate the same generation for every scope chain.
        $this->app->when(CachedSettingsRepository::class)
            ->needs(Repository::class)
            ->give(static fn ($app) => $app['cache']->store('central'));
        $this->app->scoped(abstract: SettingsCatalogCompatibility::class, concrete: CachedSettingsRepository::class);
        $this->app->singleton(abstract: ScopeLevelRegistry::class, concrete: EloquentScopeLevelRegistry::class);
        $this->app->scoped(abstract: AuditPort::class, concrete: AuditRepository::class);
        $this->app->scoped(abstract: AuditReadFeed::class, concrete: AuditReadRepository::class);
        $this->app->scoped(abstract: ErasureReviewSource::class, concrete: ErasureReviewReader::class);
        $this->app->singleton(SettingsScopeRegistry::class);
        $this->app->singleton(ModuleCatalog::class, fn (): ModuleRegistryReader => ModuleRegistryReader::fromProjectMap());
        $this->app->scoped(abstract: EventBus::class, concrete: PublishDomainEvent::class);
        $this->app->bind(CarrierInbox::class, fn (): CarrierInbox => new CarrierInbox('domain_event_inbox'));
        $this->app->bind(DeadLetter::class, fn (): DeadLetter => new DeadLetter(
            $this->app->make(TenantContext::class),
            'domain_event_outbox',
        ));
        $this->app->bind(Relay::class, OutboxRelay::class);
        $this->app->singleton(EventRegistry::class, function (Application $app): EventRegistryReader {
            $modules = array_values(array_filter(ModuleRegistryReader::fromProjectMap()->modules(),
                static fn (array $module): bool => ServiceCatalog::ownsModule($module['name'])));
            $documents = [];
            foreach ($modules as $module) {
                $path = ModulePath::resolve(base_path(), $module['name'].'/resources/events-registry.json');
                if (is_file($path)) {
                    $contents = file_get_contents($path);
                    if ($contents === false) {
                        throw new RuntimeException("Cannot read event registry {$path}.");
                    }
                    $document = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($document)) {
                        throw new JsonException("Event registry {$path} must contain a JSON object.");
                    }
                    $documents[$module['name']] = $document;
                }
            }

            return new EventRegistryReader(container: $app, documents: $documents, modules: $modules);
        });
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new PlatformTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->rule(new PlatformTenantSqlCarrierRule);
        $owners = $this->app->make(TenantSqlWriteOwnerRegistry::class);
        $owners->register(AuditRepository::class, 'write');

        // The generic SQL guards and their metadata cache are chassis (edufy/runtime, review A F1 / R1); retention
        // commands of this owner start on a fresh school-column metadata cache.
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (in_array($event->command, ['erasure:run', 'retention:purge'], true)) {
                $this->app->make(TenantSchoolColumnMetadataCache::class)->flush();
            }
        });
        $this->app->make(RegistryBinding::class)->register();
        // ADR-006: one application per service; every role of the image registers the service's own surface.
        // Routes/migrations/schedules are inert outside their role; commands only exist in the console.
        if ($this->app->runningInConsole()) {
            $this->commands([RetentionPurgeCommand::class, RunErasureCommand::class, MakeModuleCommand::class, RelaySweepCommand::class, CatalogSyncCommand::class,
                TranscriptCleanupGrantCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('erasure:run')->everyFiveMinutes()->withoutOverlapping();
            $schedule->command('retention:purge')->dailyAt('03:00')->withoutOverlapping();
        });
        $modulePath = dirname(__DIR__, 3);
        $console = $modulePath.'/routes/console.php';
        if (is_file($console)) {
            require $console;
        }

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';
        if (is_dir($candidate.'/_shared')) {
            return $candidate;
        }

        return dirname(__DIR__, 6).'/contracts';
    }
}
