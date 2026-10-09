<?php

namespace Notifications;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Notifications\Application\Categories\DatabaseCategoryRegistry;
use Notifications\Application\Categories\TrustedNotificationProducer;
use Notifications\Application\Notify;
use Notifications\Application\Ports\Academy\ClubVettingAudienceReader;
use Notifications\Application\Ports\Identity\AccountReader;
use Notifications\Application\Ports\Identity\CrisisStakeholderReader;
use Notifications\Application\Ports\Identity\ParentRelationshipReader;
use Notifications\Application\Ports\Identity\SchoolMembershipReader;
use Notifications\Application\Ports\Platform\DataLifecycleRegistry;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;
use Notifications\Application\Ports\Platform\ModuleCatalog;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Application\Ports\School\NotificationAudienceReader;
use Notifications\Application\Ports\School\ParentVisibility;
use Notifications\Application\Ports\School\TransferNotifier;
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
use Notifications\Infrastructure\Composition\NotificationsAdmission;
use Notifications\Infrastructure\Composition\NotificationsOperations;
use Notifications\Infrastructure\Erasure\NotificationErasureHandler;
use Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Notifications\Infrastructure\Tenancy\NotificationsTenantSqlExemption;
use Notifications\Infrastructure\Unavailable\AcademyClubVettingAudienceReader;
use Notifications\Infrastructure\Unavailable\IdentityAccountReader;
use Notifications\Infrastructure\Unavailable\IdentityCrisisStakeholderReader;
use Notifications\Infrastructure\Unavailable\IdentityParentRelationshipReader;
use Notifications\Infrastructure\Unavailable\IdentitySchoolMembershipReader;
use Notifications\Infrastructure\Unavailable\PlatformDataLifecycleRegistry;
use Notifications\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory;
use Notifications\Infrastructure\Unavailable\PlatformModuleCatalog;
use Notifications\Infrastructure\Unavailable\PlatformPartitionRetentionPort;
use Notifications\Infrastructure\Unavailable\PlatformRetentionDays;
use Notifications\Infrastructure\Unavailable\PlatformSettingsPort;
use Notifications\Infrastructure\Unavailable\SchoolNotificationAudienceReader;
use Notifications\Infrastructure\Unavailable\SchoolParentVisibility;
use Notifications\Presentation\Console\RelayNotificationDeliveryIntentsCommand;
use Notifications\Presentation\Console\SendDigestCommand;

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
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new NotificationsTenantSqlExemption);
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
        $this->app->bind(ModuleCatalog::class, PlatformModuleCatalog::class);
        $this->app->bind(AccountReader::class, IdentityAccountReader::class);
        $this->app->bind(LifecycleSchoolDirectory::class, PlatformLifecycleSchoolDirectory::class);
        $this->app->bind(ParentVisibility::class, SchoolParentVisibility::class);
        $this->app->bind(DataLifecycleRegistry::class, PlatformDataLifecycleRegistry::class);
        $this->app->bind(SchoolMembershipReader::class, IdentitySchoolMembershipReader::class);
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(ClubVettingAudienceReader::class, AcademyClubVettingAudienceReader::class);
        $this->app->bind(CrisisStakeholderReader::class, IdentityCrisisStakeholderReader::class);
        $this->app->bind(ParentRelationshipReader::class, IdentityParentRelationshipReader::class);
        $this->app->bind(NotificationAudienceReader::class, SchoolNotificationAudienceReader::class);
        $this->app->bind(PartitionRetentionPort::class, PlatformPartitionRetentionPort::class);
        $this->app->bind(RetentionDays::class, PlatformRetentionDays::class);
    }
}
