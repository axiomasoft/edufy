<?php

namespace Platform;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Application\Events\EventRegistryReader;
use Platform\Application\Events\PublishDomainEvent;
use Platform\Application\Lifecycle\ResolveEffectiveRetention;
use Platform\Application\Settings\SettingsResolver;
use Platform\Contracts\AuditPort;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\PartitionRetentionPort;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\SettingsScopeRegistrar;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Infrastructure\Audit\AuditRepository;
use Platform\Infrastructure\Erasure\RegistryBinding;
use Platform\Infrastructure\Lifecycle\AuditLogRetentionPolicy;
use Platform\Infrastructure\Lifecycle\PartitionRetentionRepository;
use Platform\Infrastructure\Lifecycle\RegistryImpl;
use Platform\Infrastructure\Settings\SettingsAncestrySqlGuard;
use Platform\Infrastructure\StateMachine\NamedStateMachine;
use Platform\Infrastructure\StateMachine\StateMachineRegistry;
use Platform\Infrastructure\StateMachine\StateMachineSqlGuard;
use Platform\Infrastructure\Tenancy\TenantContextResolver;
use Platform\Infrastructure\Tenancy\TenantSqlGuard;
use Platform\Presentation\Console\MakeModuleCommand;
use Platform\Presentation\Console\RelaySweepCommand;
use Platform\Presentation\Console\RetentionPurgeCommand;
use Platform\Presentation\Console\RunErasureCommand;

final class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DataLifecycleRegistry::class, RegistryImpl::class);
        $this->app->scoped(RetentionDays::class, ResolveEffectiveRetention::class);
        $this->app->scoped(PartitionRetentionPort::class, PartitionRetentionRepository::class);
        $this->app->scoped(abstract: TenantContext::class, concrete: TenantContextResolver::class);
        $this->app->scoped(abstract: SettingsPort::class, concrete: SettingsResolver::class);
        $this->app->scoped(abstract: StateMachinePort::class, concrete: NamedStateMachine::class);
        $this->app->scoped(abstract: AuditPort::class, concrete: AuditRepository::class);
        $this->app->singleton(SettingsScopeRegistry::class);
        $this->app->singleton(SettingsScopeRegistrar::class, fn ($app): SettingsScopeRegistry => $app->make(SettingsScopeRegistry::class));
        $this->app->singleton(StateMachineRegistry::class);
        $this->app->singleton(TenantSqlGuard::class);
        $this->app->scoped(abstract: EventBus::class, concrete: PublishDomainEvent::class);
        $this->app->singleton(EventRegistry::class, function ($app): EventRegistryReader {
            $map = file_get_contents(base_path('docs/03_Dev/design/19_MODULE_MAP.md'));
            preg_match('/```json\s*(\{.*?\})\s*```/s', $map, $matches);
            $modules = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR)['modules'];
            $documents = [];
            foreach ($modules as $module) {
                $path = base_path('Modules/'.$module['name'].'/resources/events-registry.json');
                if (is_file($path)) {
                    $documents[$module['name']] = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                }
            }

            return new EventRegistryReader(container: $app, documents: $documents, modules: $modules);
        });
    }

    public function boot(): void
    {
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $event->connection->beforeExecuting(function (string $sql, array $bindings, $connection): void {
                $this->app->make(SettingsAncestrySqlGuard::class)->check(sql: $sql, bindings: $bindings, connection: $connection);
                $this->app->make(StateMachineSqlGuard::class)->check($sql);
                $this->app->make(TenantSqlGuard::class)->check(sql: $sql, bindings: $bindings, connection: $connection);
            });
        });
        $this->app->make(DataLifecycleRegistry::class)->register(model: AuditLog::class, policy: AuditLogRetentionPolicy::class);
        $this->app->make(RegistryBinding::class)->register();
        $this->commands([RetentionPurgeCommand::class, RunErasureCommand::class]);
        $this->app->make(Schedule::class)->command('erasure:run')->everyFiveMinutes()->withoutOverlapping();
        $this->app->make(Schedule::class)->command('retention:purge')->dailyAt('03:00')->withoutOverlapping();
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $this->commands(commands: [MakeModuleCommand::class, RelaySweepCommand::class]);
    }
}
