<?php

namespace Notifications;

use Contingent\Contracts\TransferNotifier;
use Illuminate\Support\ServiceProvider;
use Notifications\Application\NotifyAction;
use Notifications\Application\ResolvePreferencesAction;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Channels\InAppChannelDriver;
use Notifications\Infrastructure\Channels\UnconfiguredChannelDriver;
use Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Platform\Contracts\AuditPort;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: TransferNotifier::class, concrete: Infrastructure\TransferNotifier::class);
        $this->app->bind(abstract: PreferenceResolver::class, concrete: ResolvePreferencesAction::class);
        $this->app->bind(NotificationBus::class, function (): NotifyAction {
            $drivers = [
                NotificationChannel::InApp->value => new InAppChannelDriver,
                NotificationChannel::Push->value => new UnconfiguredChannelDriver(channel: NotificationChannel::Push),
                NotificationChannel::Email->value => new UnconfiguredChannelDriver(channel: NotificationChannel::Email),
                NotificationChannel::Sms->value => new UnconfiguredChannelDriver(channel: NotificationChannel::Sms),
            ];

            return new NotifyAction(
                preferences: $this->app->make(PreferenceResolver::class),
                allowlist: $this->app->make(ChannelAllowlist::class),
                settings: $this->app->make(SettingsPort::class),
                tenant: $this->app->make(TenantContext::class),
                audit: $this->app->make(AuditPort::class),
                drivers: $drivers,
            );
        });
    }

    public function boot(): void
    {
        $this->app->make(DataLifecycleRegistry::class)->register(model: Notification::class, policy: NotificationRetentionPolicy::class);
        $this->app->make(\Platform\Contracts\DataLifecycleRegistry::class)->registerErasure(contour: 'notifications', handler: \Notifications\Infrastructure\Erasure\NotificationErasureHandler::class, models: [\Notifications\Domain\Models\Notification::class, \Notifications\Domain\Models\NotificationPreference::class], retentionBasis: 'DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.');
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
