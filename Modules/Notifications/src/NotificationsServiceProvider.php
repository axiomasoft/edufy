<?php

namespace Notifications;

use Contingent\Contracts\TransferNotifier;
use Identity\Contracts\AccountReader;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Journal\Contracts\ParentVisibility;
use Notifications\Application\NotifyAction;
use Notifications\Application\ResolvePreferencesAction;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Channels\InAppChannelDriver;
use Notifications\Infrastructure\Channels\UnconfiguredChannelDriver;
use Notifications\Infrastructure\Erasure\NotificationErasureHandler;
use Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Notifications\Presentation\Console\RelayNotificationDeliveryIntentsCommand;
use Notifications\Presentation\Console\SendDigestCommand;
use Platform\Contracts\AuditPort;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\TenantContext;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: TransferNotifier::class, concrete: Infrastructure\TransferNotifier::class);
        $this->app->singleton(EventRoutingRegistry::class, fn (): EventRoutingRegistry => new EventRoutingRegistry(routes: require dirname(__DIR__).'/resources/event-routing.php'));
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
                tenant: $this->app->make(TenantContext::class),
                audit: $this->app->make(AuditPort::class),
                visibility: $this->app->make(ParentVisibility::class),
                drivers: $drivers,
                accounts: $this->app->make(AccountReader::class),
                recipientSettings: $this->app->make(Application\RecipientSettings::class),
            );
        });
    }

    public function boot(): void
    {
        $this->app->make(DataLifecycleRegistry::class)->register(model: Notification::class, policy: NotificationRetentionPolicy::class);
        $this->commands(commands: [SendDigestCommand::class, RelayNotificationDeliveryIntentsCommand::class]);
        $this->app->make(Schedule::class)->command('notifications:send-digest')->everyMinute()->withoutOverlapping();
        $this->app->make(Schedule::class)->command('notifications:relay-delivery-intents')->everyMinute()->withoutOverlapping();

        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'notifications', handler: NotificationErasureHandler::class, models: [Notification::class, NotificationPreference::class, NotificationDeliveryIntent::class], retentionBasis: 'DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.');
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
