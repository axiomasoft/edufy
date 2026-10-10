<?php

namespace Platform;

use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\Database\Tenancy\TenantSchoolColumnMetadataCache;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Application\Lifecycle\ResolveEffectiveRetention;
use Platform\Application\Registry\ModuleRegistryReader;
use Platform\Application\Settings\SettingsResolver;
use Platform\Contracts\AccountRetentionClock;
use Platform\Contracts\AuditReadFeed;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureReviewSource;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\ModuleCatalog;
use Platform\Contracts\PartitionRetentionPort;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\RetentionHoldFacts;
use Platform\Contracts\ScopeLevelRegistry;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Infrastructure\Audit\AuditReadRepository;
use Platform\Infrastructure\Erasure\ErasureReviewReader;
use Platform\Infrastructure\Erasure\RegistryBinding;
use Platform\Infrastructure\Lifecycle\AuditLogRetentionPolicy;
use Platform\Infrastructure\Lifecycle\CommunicationsRetentionGuard;
use Platform\Infrastructure\Lifecycle\PartitionRetentionRepository;
use Platform\Infrastructure\Lifecycle\RegistryImpl;
use Platform\Infrastructure\Settings\EloquentScopeLevelRegistry;
use Platform\Infrastructure\Tenancy\PlatformTenantSqlCarrierRule;
use Platform\Infrastructure\Tenancy\PlatformTenantSqlExemption;
use Platform\Infrastructure\Unavailable\UnavailableAccountRetentionClock;
use Platform\Infrastructure\Unavailable\UnavailableLifecycleSchoolDirectory;
use Platform\Presentation\Console\MakeModuleCommand;
use Platform\Presentation\Console\RetentionPurgeCommand;
use Platform\Presentation\Console\RunErasureCommand;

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
        $this->app->scoped(abstract: AuditReadFeed::class, concrete: AuditReadRepository::class);
        $this->app->scoped(abstract: ErasureReviewSource::class, concrete: ErasureReviewReader::class);
        $this->app->singleton(SettingsScopeRegistry::class);
        $this->app->singleton(ModuleCatalog::class, fn (): ModuleRegistryReader => ModuleRegistryReader::fromProjectMap());
        // B1.1: EventBus / EventRegistry / AuditPort are owner-local chassis (edufy/outbox, OutboxServiceProvider) in every
        // service with a schema; Platform keeps only the catalog/transport maintenance role (tools/bin/db transport-*).
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new PlatformTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->rule(new PlatformTenantSqlCarrierRule);

        // The generic SQL guards and their metadata cache are chassis (edufy/runtime, review A F1 / R1); retention
        // commands of this owner start on a fresh school-column metadata cache.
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
            $this->commands([RetentionPurgeCommand::class, RunErasureCommand::class, MakeModuleCommand::class]);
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
