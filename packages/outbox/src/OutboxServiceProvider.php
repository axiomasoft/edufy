<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Outbox\Console\AuditPartitionsCommand;
use Edufy\Outbox\Console\RelayCommand;
use Edufy\Outbox\Integration\IntegrationClient;
use Edufy\Outbox\Tenancy\OutboxTenantSqlCarrierRule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * B1.1: owner-local EventBus / EventRegistry / AuditPort of a service with its own schema (every owner app lists this
 * provider; tools/bin/new-service). Carriers live in the service's own schema (database/migrations of this package:
 * domain_event_outbox, domain_event_inbox, audit_log), bound to the service's own connection. The relay runs from the
 * scheduler (`outbox:relay` every minute) and is woken after commit through the service's own queue.
 */
final class OutboxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(OutboxSettings::class, fn (Application $app): OutboxSettings => OutboxSettings::fromConfig((array) $app['config']->get('outbox', [])));
        $this->app->singleton(EventRegistry::class, fn (Application $app): LocalEventRegistry => LocalEventRegistry::fromService($app, $app->basePath()));
        $this->app->scoped(EventBus::class, OutboxEventBus::class);
        $this->app->scoped(AuditPort::class, OwnerAuditLog::class);
        $this->app->singleton(IntegrationClient::class);
        $this->app->scoped(OutboxReader::class);
    }

    public function boot(): void
    {
        $this->app->make(TenantSqlCarrierPolicies::class)->rule(new OutboxTenantSqlCarrierRule);
        $owners = $this->app->make(TenantSqlWriteOwnerRegistry::class);
        $owners->register(OwnerAuditLog::class, 'write');
        $owners->register(OutboxWriter::class, 'append');
        $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');
        if ($this->app->runningInConsole()) {
            $this->commands([RelayCommand::class, AuditPartitionsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('outbox:relay')->everyMinute()->withoutOverlapping();
        });
    }
}
