<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Providers;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Outbox\DeferredIntent;
use Edufy\Outbox\LocalEventRegistry;
use Edufy\Outbox\PolicySnapshotInvalidator;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Notifications\Application\Categories\DatabaseCategoryRegistry;
use Notifications\Application\Categories\TrustedNotificationProducer;
use Notifications\Application\Consumers\CommerceRealtimeAlertConsumer;
use Notifications\Application\Consumers\SweepPendingRealtimeDeliveryIntents;
use Notifications\Application\Delivery\ExternalDeliveryProvider;
use Notifications\Application\Delivery\ExternalIntentMachine;
use Notifications\Application\Delivery\QualifiedLearningExpiryDelivery;
use Notifications\Application\Delivery\QualifiedNotificationCascadeErasure;
use Notifications\Application\Notify;
use Notifications\Application\Ports\Academy\ClubVettingAudienceReader;
use Notifications\Application\Ports\Community\RealtimeAlertPort;
use Notifications\Application\Ports\Identity\AccountReader;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Application\Ports\Platform\DataLifecycleRegistry;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Application\Ports\School\CrisisStakeholderReader;
use Notifications\Application\Ports\School\ManualCrisisStaffAudience;
use Notifications\Application\Ports\School\ParentVisibility;
use Notifications\Application\Ports\School\SchoolMembershipReader;
use Notifications\Application\Ports\School\TransferNotifier;
use Notifications\Application\RecipientSettings;
use Notifications\Application\ResolvePreferences;
use Notifications\Application\Routing\EventRoutingRegistry;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationProducer;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Contracts\RecipientDisclosureAuthorityPort;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Channels\InAppChannelDriver;
use Notifications\Infrastructure\Channels\UnconfiguredChannelDriver;
use Notifications\Infrastructure\Clients\Community\HttpRealtimeAlertClient;
use Notifications\Infrastructure\Clients\Identity\HttpAccountReader;
use Notifications\Infrastructure\Clients\Identity\HttpIdentityContacts;
use Notifications\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use Notifications\Infrastructure\Clients\School\HttpClubVettingAudienceReader;
use Notifications\Infrastructure\Clients\School\HttpCrisisStakeholderReader;
use Notifications\Infrastructure\Clients\School\HttpManualCrisisStaffAudience;
use Notifications\Infrastructure\Clients\School\HttpParentVisibility;
use Notifications\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use Notifications\Infrastructure\Composition\NotificationsAdmission;
use Notifications\Infrastructure\Composition\NotificationsOperations;
use Notifications\Infrastructure\Delivery\SandboxExternalDeliveryProvider;
use Notifications\Infrastructure\Erasure\NotificationErasureHandler;
use Notifications\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Notifications\Infrastructure\Settings\PolicySnapshotSettings;
use Notifications\Infrastructure\Settings\SnapshotRetentionDays;
use Notifications\Infrastructure\Tenancy\NotificationsTenantSqlExemption;
use Notifications\Infrastructure\Unavailable\Domain\UnavailableRecipientDisclosureAuthority;
use Notifications\Infrastructure\Unavailable\PlatformPartitionRetentionPort;
use Notifications\Infrastructure\Unavailable\SchoolCrisisStakeholderReader;
use Notifications\Presentation\Console\CatalogSyncCommand;
use Notifications\Presentation\Console\DeliverCrisisInboxCommand;
use Notifications\Presentation\Console\DeliverManualCrisisInboxCommand;
use Notifications\Presentation\Console\RelayExternalIntentsCommand;
use Notifications\Presentation\Console\RelayNotificationDeliveryIntentsCommand;
use Notifications\Presentation\Console\SendDigestCommand;
use Notifications\Presentation\Internal\IntentHandlers;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class NotificationsServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/wire.php', 'notifications.wire');
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/lifecycle-school-directory.php', 'notifications.lifecycle_school_directory');
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/billing-alert-recipients.php', 'notifications.billing_alert_recipients');
        $this->registerWire();
        $this->registerRealtimeAlerts();
        $this->app->singleton(ExternalDeliveryProvider::class, SandboxExternalDeliveryProvider::class);
        $this->app->singleton(ContactDirectory::class, fn (): ContactDirectory => new HttpIdentityContacts($this->identityClient(), $this->identityContext()));
        $this->app->singleton(ExternalIntentMachine::class);
        $this->registerUnavailableAdapters();
        $this->app->beforeResolving(function ($abstract): void {
            // ACK read admission is independent of lifecycle context and purge admission.
            if (ltrim($abstract, '\\') === LifecycleSchoolDirectory::class) {
                return;
            }
            $capability = NotificationsOperations::pending()[ltrim($abstract, '\\')] ?? null;
            if ($capability !== null) {
                NotificationsAdmission::require($capability);
            }
        });
        $this->app->bind(CategoryRegistry::class, DatabaseCategoryRegistry::class);
        $this->app->scoped(TrustedNotificationProducer::class);
        $this->app->bind(NotificationProducer::class, fn () => $this->app->make(TrustedNotificationProducer::class));
        $this->app->bind(abstract: TransferNotifier::class, concrete: \Notifications\Infrastructure\TransferNotifier::class);
        $this->app->singleton(EventRoutingRegistry::class, function (): EventRoutingRegistry {
            $routes = require dirname(__DIR__, 3).'/resources/event-routing.php';
            if (! is_array($routes)) {
                throw new \LogicException('Notification event routes must be an array.');
            }

            $routes = array_replace($routes, [
                'billing.balance.low' => ['category' => 'billing', 'audience' => 'billing', 'entity_field' => 'account_ref', 'visibility' => 'recipient'],
                'billing.burn.threshold' => ['category' => 'billing', 'audience' => 'billing', 'entity_field' => 'account_ref', 'visibility' => 'recipient'],
                'billing.invoice.issued' => ['category' => 'billing', 'audience' => 'billing', 'entity_field' => 'invoice_ref', 'visibility' => 'recipient'],
                'billing.overage.billed' => ['category' => 'billing', 'audience' => 'billing', 'entity_field' => 'window_id', 'visibility' => 'recipient'],
                'commerce.order.paid' => ['category' => 'commerce', 'audience' => 'customer', 'entity_field' => 'order_id', 'visibility' => 'recipient'],
                'commerce.subscription.changed' => ['category' => 'commerce', 'audience' => 'customer', 'entity_field' => 'subscription_ref', 'visibility' => 'recipient'],
            ]);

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
                recipientSettings: $this->app->make(RecipientSettings::class),
            );
        });
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new NotificationsTenantSqlExemption);
        $this->app->make(LifecycleRegistrar::class)->register(model: Notification::class, policy: NotificationRetentionPolicy::class);
        if ($this->app->runningInConsole()) {
            Artisan::command('notifications:realtime:sweep', function (): void {
                app(SweepPendingRealtimeDeliveryIntents::class)->sweep();
            });
            $this->commands(commands: [CatalogSyncCommand::class, SendDigestCommand::class, RelayNotificationDeliveryIntentsCommand::class, RelayExternalIntentsCommand::class, DeliverCrisisInboxCommand::class, DeliverManualCrisisInboxCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('edufy:outbox:sweep')->everyMinute()->withoutOverlapping();
            $schedule->command('notifications:realtime:sweep')->everyMinute()->withoutOverlapping();
            $schedule->command('notifications:send-digest')->everyMinute()->withoutOverlapping();
            $schedule->command('notifications:relay-delivery-intents')->everyMinute()->withoutOverlapping();
            $schedule->command('notifications:relay-external-intents')->everyMinute()->withoutOverlapping();
            $schedule->command('notifications:deliver-crisis-inbox')->everyMinute()->withoutOverlapping();
            $schedule->command('notifications:deliver-manual-crisis-inbox')->everyMinute()->withoutOverlapping();
        });

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'notifications', handler: NotificationErasureHandler::class, models: [Notification::class, NotificationPreference::class, NotificationDeliveryIntent::class], retentionBasis: 'DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.');
        $modulePath = dirname(__DIR__, 3);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }

    private function registerRealtimeAlerts(): void
    {
        $this->app->bind(RealtimeAlertPort::class, fn (): RealtimeAlertPort => new HttpRealtimeAlertClient($this->communityClient(...)));

        $this->app->extend(EventRegistry::class, function (EventRegistry $registered): EventRegistry {
            $document = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/events-registry.json'), true, flags: JSON_THROW_ON_ERROR);
            $document['handlers']['notify.route_event'] = CommerceRealtimeEventHandler::class;
            $imports = array_values(array_filter($registered->all(), static fn (array $entry): bool => $entry['owner_module'] !== 'Notifications'));
            $known = array_map(static fn (array $entry): string => $entry['name'].':'.$entry['schema_version'], $imports);
            foreach (CommerceRealtimeAlertConsumer::VERSIONS as $name => $version) {
                if (in_array($name.':'.$version, $known, true)) {
                    continue;
                }
                $imports[] = [
                    'name' => $name, 'schema_version' => $version, 'owner_module' => str_starts_with($name, 'billing.') ? 'Billing' : 'Marketplace',
                    'class' => EventEnvelopeData::class, 'subscribers' => ['notify.route_event'],
                ];
            }

            return new LocalEventRegistry($this->app, [
                'Notifications' => $document,
                '_carrier' => ['handlers' => [PolicySnapshotInvalidator::consumerKey('notifications') => PolicySnapshotInvalidator::class]],
            ], $imports);
        });
    }

    private function communityClient(): WireClient
    {
        $url = getenv('NOTIFICATIONS_COMMUNITY_URL');
        $secret = getenv('NOTIFICATIONS_COMMUNITY_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            throw new CapabilityUnavailable('community.realtime.publish_alert', 'community', 'wire_configuration_missing');
        }

        return new WireClient(new ContractCatalog($this->contractsDir()),
            new OwnerEndpoint('notifications', 'community', $url, $secret, $this->app->environment('local', 'testing')));
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(AccountReader::class, fn (): AccountReader => new HttpAccountReader($this->identityParentClient(), $this->identityParentContext()));
        $this->app->bind(LifecycleSchoolDirectory::class, fn (): LifecycleSchoolDirectory => $this->acknowledgedSchoolDirectory());
        $this->app->bind(ParentVisibility::class, fn (): ParentVisibility => new HttpParentVisibility($this->schoolClient(), $this->schoolContext()));
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bind(SchoolMembershipReader::class, fn () => new HttpSchoolMembershipReader($this->schoolClient()));
        $this->app->bind(ManualCrisisStaffAudience::class, fn () => new HttpManualCrisisStaffAudience($this->schoolClient(), $this->app->make(TenantContext::class)));
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(ClubVettingAudienceReader::class, fn () => new HttpClubVettingAudienceReader($this->schoolClient(), $this->app->make(TenantContext::class)));
        $this->app->bind(CrisisStakeholderReader::class, function (): CrisisStakeholderReader {
            $url = getenv('NOTIFICATIONS_SCHOOL_URL');
            $secret = getenv('NOTIFICATIONS_SCHOOL_CREDENTIAL');
            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return new SchoolCrisisStakeholderReader;
            }

            return new HttpCrisisStakeholderReader($this->schoolClient(), $this->app->make(TenantContext::class));
        });
        $this->app->bind(PartitionRetentionPort::class, PlatformPartitionRetentionPort::class);
        $this->app->bind(RetentionDays::class, SnapshotRetentionDays::class);
        $this->app->bindIf(RecipientDisclosureAuthorityPort::class, UnavailableRecipientDisclosureAuthority::class);
        $this->app->scoped(QualifiedLearningExpiryDelivery::class, QualifiedLearningExpiryDelivery::class);
        $this->app->scoped(QualifiedNotificationCascadeErasure::class, QualifiedNotificationCascadeErasure::class);
    }

    /** Dedicated ACK read credential; no inventory or deletion authority. */
    private function acknowledgedSchoolDirectory(): HttpAcknowledgedLifecycleSchoolDirectory
    {
        $capability = 'notifications.platform.lifecycle_school_directory.read';
        $url = config('notifications.lifecycle_school_directory.url');
        $parts = is_string($url) ? parse_url($url) : false;
        $credential = config('notifications.lifecycle_school_directory.credential');
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;
        if (config('notifications.lifecycle_school_directory.enabled') !== true
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) !== 0
            || ! is_string($secret) || preg_match('/\A[A-Za-z0-9._~+\/-]{32,}={0,2}\z/', $secret) !== 1
            || $secret === getenv('NOTIFICATIONS_PLATFORM_CREDENTIAL')
            || ($credential['caller'] ?? null) !== 'notifications' || ($credential['owner'] ?? null) !== 'platform'
            || ($credential['operations'] ?? null) !== ['platform.lifecycle_school_directory.read']) {
            throw new CapabilityUnavailable($capability, 'notifications', 'ack_directory_configuration_incomplete');
        }
        ServiceCatalog::requireCapability($capability, 'notifications');
        if ((ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['owner'] ?? null) !== 'notifications') {
            throw new CapabilityUnavailable($capability, 'notifications', 'ack_directory_approval_owner_mismatch');
        }

        return new HttpAcknowledgedLifecycleSchoolDirectory($this->app->makeWith(WireClient::class, [
            'catalog' => new ContractCatalog($this->contractsDir()),
            'endpoint' => new OwnerEndpoint('notifications', 'platform', $url, $secret, testing: $this->app->environment('local', 'testing')),
        ]), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose,
        ]));
    }

    private function registerWire(): void
    {
        $this->app->singleton(IdempotencyRegistry::class, fn () => new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: 'ntf_wire_commands', owner: 'notifications',
        ));
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = new ContractCatalog($this->contractsDir());
            $entries = config('notifications.wire.credentials');
            $handlers = new HandlerRegistry($catalog, 'notifications');
            $handlers->bind('notifications.intents.submit', fn ($request) => $this->app->make(IntentHandlers::class)->submit($request), static fn ($r): string => 'service:'.$r->caller->service);
            $handlers->bind('notifications.intents.status', fn ($request) => $this->app->make(IntentHandlers::class)->status($request));

            return new WireKernel(
                catalog: $catalog,
                owner: 'notifications',
                credentials: new CredentialStore('notifications', is_array($entries) ? $entries : [], $this->app->environment('production')),
                handlers: $handlers,
                registry: $this->app->make(IdempotencyRegistry::class),
            );
        });
    }

    private function identityClient(): WireClient
    {
        $secret = getenv('NOTIFICATIONS_IDENTITY_CREDENTIAL');
        $url = getenv('NOTIFICATIONS_IDENTITY_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('notifications.identity.contacts.resolve', 'identity', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('b', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('notifications', 'identity', $url, $secret, $testing));
    }

    /** @return \Closure(): CallContext */
    private function identityContext(): \Closure
    {
        return fn (): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'contacts.resolve',
        ]);
    }

    /** wire client of the identity owner (NOTIFICATIONS_IDENTITY_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function identityParentClient(): WireClient
    {
        $secret = getenv('NOTIFICATIONS_IDENTITY_CREDENTIAL');
        $url = getenv('NOTIFICATIONS_IDENTITY_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('notifications.identity', 'identity', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('i', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('notifications', 'identity', $url, $secret, $testing));
    }

    /** @return \Closure(string): CallContext */
    private function identityParentContext(): \Closure
    {
        return static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose]);
    }

    /** wire client of the school owner (NOTIFICATIONS_SCHOOL_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function schoolClient(): WireClient
    {
        $secret = getenv('NOTIFICATIONS_SCHOOL_CREDENTIAL');
        $url = getenv('NOTIFICATIONS_SCHOOL_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('notifications.school', 'school', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('s', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('notifications', 'school', $url, $secret, $testing));
    }

    /** @return \Closure(string): CallContext school scope of the current tenant (a delivery runs in its school) */
    private function schoolContext(): \Closure
    {
        return function (string $purpose): CallContext {
            $schoolId = $this->app->make(TenantContext::class)->key()->storedId();
            if (! is_string($schoolId)) {
                throw new CapabilityUnavailable('notifications.school.'.$purpose, 'school', 'school_scope_required');
            }

            return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose]);
        };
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

final readonly class CommerceRealtimeEventHandler
{
    public function __construct(private CommerceRealtimeAlertConsumer $realtime, private RouteDomainEventListener $legacy) {}

    public function handle(EventEnvelopeData $event): ?DeferredIntent
    {
        if ((CommerceRealtimeAlertConsumer::VERSIONS[$event->name] ?? null) === $event->schemaVersion) {
            $this->realtime->record($event);

            return null;
        }

        return $this->legacy->handle($event);
    }
}
