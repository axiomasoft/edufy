<?php

namespace Platform;

use Edufy\Runtime\ServiceCatalog;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use JsonException;
use Platform\Application\Events\EventRegistryReader;
use Platform\Application\Events\PublishDomainEvent;
use Platform\Application\Lifecycle\ResolveEffectiveRetention;
use Platform\Application\Registry\ModuleRegistryReader;
use Platform\Application\Settings\SettingsResolver;
use Edufy\Kernel\Audit\AuditPort;
use Platform\Contracts\AccountRetentionClock;
use Platform\Contracts\AuditReadFeed;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureReviewSource;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\ModuleCatalog;
use Platform\Contracts\PartitionRetentionPort;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\RetentionHoldFacts;
use Platform\Contracts\ScopeLevelRegistry;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Infrastructure\Audit\AuditReadRepository;
use Platform\Infrastructure\Audit\AuditRepository;
use Platform\Infrastructure\Erasure\ErasureReviewReader;
use Platform\Infrastructure\Erasure\RegistryBinding;
use Platform\Infrastructure\Lifecycle\AuditLogRetentionPolicy;
use Platform\Infrastructure\Lifecycle\CommunicationsRetentionGuard;
use Platform\Infrastructure\Lifecycle\PartitionRetentionRepository;
use Platform\Infrastructure\Lifecycle\RegistryImpl;
use Platform\Infrastructure\Settings\EloquentScopeLevelRegistry;
use Platform\Infrastructure\Settings\SettingsAncestrySqlGuard;
use Platform\Infrastructure\StateMachine\NamedStateMachine;
use Edufy\Kernel\StateMachine\StateMachineRegistry;
use Edufy\Kernel\StateMachine\StateMachineSqlGuard;
use Platform\Infrastructure\Tenancy\TenantSchoolColumnMetadataCache;
use Platform\Infrastructure\Tenancy\TenantSqlGuard;
use Platform\Infrastructure\Unavailable\UnavailableAccountRetentionClock;
use Platform\Infrastructure\Unavailable\UnavailableLifecycleSchoolDirectory;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Platform\Presentation\Console\MakeModuleCommand;
use Platform\Presentation\Console\RelaySweepCommand;
use Platform\Presentation\Console\RetentionPurgeCommand;
use Platform\Presentation\Console\RunErasureCommand;
use RuntimeException;

final class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DataLifecycleRegistry::class, RegistryImpl::class);
        $this->app->singleton(RetentionHoldFacts::class, CommunicationsRetentionGuard::class);
        $this->app->scoped(RetentionDays::class, ResolveEffectiveRetention::class);
        $this->app->scoped(PartitionRetentionPort::class, PartitionRetentionRepository::class);
        $this->app->bindIf(AccountRetentionClock::class, UnavailableAccountRetentionClock::class);
        $this->app->bindIf(LifecycleSchoolDirectory::class, UnavailableLifecycleSchoolDirectory::class);
        $this->app->scoped(abstract: SettingsPort::class, concrete: SettingsResolver::class);
        $this->app->singleton(abstract: ScopeLevelRegistry::class, concrete: EloquentScopeLevelRegistry::class);
        $this->app->scoped(abstract: StateMachinePort::class, concrete: NamedStateMachine::class);
        $this->app->scoped(abstract: AuditPort::class, concrete: AuditRepository::class);
        $this->app->scoped(abstract: AuditReadFeed::class, concrete: AuditReadRepository::class);
        $this->app->scoped(abstract: ErasureReviewSource::class, concrete: ErasureReviewReader::class);
        $this->app->singleton(SettingsScopeRegistry::class);
        $this->app->singleton(TenantSchoolColumnMetadataCache::class);
        $this->app->singleton(TenantSqlGuard::class);
        $this->app->singleton(ModuleCatalog::class, fn (): ModuleRegistryReader => ModuleRegistryReader::fromProjectMap());
        $this->app->scoped(abstract: EventBus::class, concrete: PublishDomainEvent::class);
        $this->app->singleton(EventRegistry::class, function (Application $app): EventRegistryReader {
            $modules = array_values(array_filter(ModuleRegistryReader::fromProjectMap()->modules(),
                static fn (array $module): bool => ServiceCatalog::ownsModule($module['name'])));
            $documents = [];
            foreach ($modules as $module) {
                $path = \Edufy\Kernel\Support\ModulePath::resolve(base_path(), $module['name'].'/resources/events-registry.json');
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
        $owners = $this->app->make(TenantSqlWriteOwnerRegistry::class);
        $owners->register(AuditRepository::class, 'write');
        $owners->register(NamedStateMachine::class, 'writeStatus', 'writeState');

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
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
                /** @var array<int, mixed> $bindings */
                $this->app->make(SettingsAncestrySqlGuard::class)->check(sql: $sql, bindings: $bindings, connection: $connection);
                $this->app->make(StateMachineSqlGuard::class)->check($sql);
                $this->app->make(TenantSqlGuard::class)->check(sql: $sql, bindings: array_values($bindings), connection: $connection);
            });
        });

        Event::listen(MigrationsEnded::class, function (): void {
            $this->app->make(TenantSchoolColumnMetadataCache::class)->flush();
        });
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (in_array($event->command, ['erasure:run', 'retention:purge'], true)) {
                $this->app->make(TenantSchoolColumnMetadataCache::class)->flush();
            }
        });
        $this->app->make(DataLifecycleRegistry::class)->register(model: AuditLog::class, policy: AuditLogRetentionPolicy::class);
        $this->app->make(RegistryBinding::class)->register();
        // ADR-006: one application per service; every role of the image registers the service's own surface.
        // Routes/migrations/schedules are inert outside their role; commands only exist in the console.
        if ($this->app->runningInConsole()) {
            $this->commands([RetentionPurgeCommand::class, RunErasureCommand::class, MakeModuleCommand::class, RelaySweepCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('erasure:run')->everyFiveMinutes()->withoutOverlapping();
            $schedule->command('retention:purge')->dailyAt('03:00')->withoutOverlapping();
        });
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
