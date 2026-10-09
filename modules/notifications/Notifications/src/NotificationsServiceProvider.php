<?php

namespace Notifications;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Application\Ports\School\TransferNotifier;
use Notifications\Application\Ports\Identity\AccountReader;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Notifications\Application\Ports\School\ParentVisibility;
use Notifications\Application\Categories\DatabaseCategoryRegistry;
use Notifications\Application\Categories\TrustedNotificationProducer;
use Notifications\Application\Notify;
use Notifications\Application\ResolvePreferences;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationProducer;
use Notifications\Contracts\PreferenceResolver;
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
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Notifications\Infrastructure\Composition\NotificationsOperations;
use Edufy\Kernel\Tenancy\TenantContext;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $this->app->beforeResolving(function ($abstract): void {
            $capability = NotificationsOperations::pending()[ltrim($abstract, '\\')] ?? null;
            if ($capability !== null) {
                NotificationsAdmission::require($capability);
            }
        });
        $this->app->bind(CategoryRegistry::class, DatabaseCategoryRegistry::class);
        $this->app->scoped(TrustedNotificationProducer::class);
        $this->app->bind(NotificationProducer::class, fn () => $this->app->make(TrustedNotificationProducer::class));
        $this->app->bind(abstract: TransferNotifier::class, concrete: Infrastructure\TransferNotifier::class);
        $this->app->singleton(EventRoutingRegistry::class, function (): EventRoutingRegistry {
            $routes = require dirname(__DIR__).'/resources/event-routing.php';
            if (! is_array($routes)) {
                throw new \LogicException('Notification event routes must be an array.');
            }

            /** @var array<string, array{category: string, audience: string, entity_field?: string, visibility?: string}> $routes */
            return new EventRoutingRegistry(routes: $routes);
        });
        $this->app->bind(abstract: PreferenceResolver::class, concrete: ResolvePreferences::class);
        $this->app->bind(NotificationBus::class, function (): Notify {
            NotificationsAdmission::require('notifications.delivery.send');
            $drivers = [
                NotificationChannel::InApp->value => new InAppChannelDriver,
                NotificationChannel::Push->value => new UnconfiguredChannelDriver(channel: NotificationChannel::Push),
                NotificationChannel::Email->value => new UnconfiguredChannelDriver(channel: NotificationChannel::Email),
                NotificationChannel::Sms->value => new UnconfiguredChannelDriver(channel: NotificationChannel::Sms),
            ];

            return new Notify(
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
        $this->app->make(LifecycleRegistrar::class)->register(model: Notification::class, policy: NotificationRetentionPolicy::class);
        if ($this->app->runningInConsole()) {
            $this->commands(commands: [SendDigestCommand::class, RelayNotificationDeliveryIntentsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('notifications:send-digest')->everyMinute()->withoutOverlapping();
            $schedule->command('notifications:relay-delivery-intents')->everyMinute()->withoutOverlapping();
        });

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'notifications', handler: NotificationErasureHandler::class, models: [Notification::class, NotificationPreference::class, NotificationDeliveryIntent::class], retentionBasis: 'DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.');
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }

    /** A2.4: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(\Notifications\Application\Ports\Platform\ModuleCatalog::class, \Notifications\Infrastructure\Unavailable\PlatformModuleCatalog::class);
        $this->app->bind(\Notifications\Application\Ports\Identity\AccountReader::class, \Notifications\Infrastructure\Unavailable\IdentityAccountReader::class);
        $this->app->bind(\Notifications\Application\Ports\Platform\LifecycleSchoolDirectory::class, \Notifications\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory::class);
        $this->app->bind(\Notifications\Application\Ports\School\ParentVisibility::class, \Notifications\Infrastructure\Unavailable\SchoolParentVisibility::class);
        $this->app->bind(\Notifications\Application\Ports\Platform\DataLifecycleRegistry::class, \Notifications\Infrastructure\Unavailable\PlatformDataLifecycleRegistry::class);
        $this->app->bind(\Notifications\Application\Ports\Identity\SchoolMembershipReader::class, \Notifications\Infrastructure\Unavailable\IdentitySchoolMembershipReader::class);
        $this->app->bind(\Notifications\Application\Ports\Platform\SettingsPort::class, \Notifications\Infrastructure\Unavailable\PlatformSettingsPort::class);
        $this->app->bind(\Notifications\Application\Ports\Academy\ClubVettingAudienceReader::class, \Notifications\Infrastructure\Unavailable\AcademyClubVettingAudienceReader::class);
        $this->app->bind(\Notifications\Application\Ports\Identity\CrisisStakeholderReader::class, \Notifications\Infrastructure\Unavailable\IdentityCrisisStakeholderReader::class);
        $this->app->bind(\Notifications\Application\Ports\Identity\ParentRelationshipReader::class, \Notifications\Infrastructure\Unavailable\IdentityParentRelationshipReader::class);
        $this->app->bind(\Notifications\Application\Ports\School\NotificationAudienceReader::class, \Notifications\Infrastructure\Unavailable\SchoolNotificationAudienceReader::class);
        $this->app->bind(\Notifications\Application\Ports\Platform\PartitionRetentionPort::class, \Notifications\Infrastructure\Unavailable\PlatformPartitionRetentionPort::class);
        $this->app->bind(\Notifications\Application\Ports\Platform\RetentionDays::class, \Notifications\Infrastructure\Unavailable\PlatformRetentionDays::class);
    }
}
