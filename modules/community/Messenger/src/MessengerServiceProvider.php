<?php

declare(strict_types=1);

namespace Messenger;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Contracts\Routing\Registrar;
use Illuminate\Support\ServiceProvider;
use Messenger\Application\Ports\Academy\ClubLeadership;
use Messenger\Application\Ports\Academy\ClubMembershipReader;
use Messenger\Application\Ports\Identity\AccountFacts;
use Messenger\Application\Ports\Identity\ParentRelationshipReader;
use Messenger\Application\Ports\Identity\SchoolMembershipReader;
use Messenger\Application\Ports\Identity\StudentAgeReader;
use Messenger\Application\Ports\Moderation\ActiveComplaintReader;
use Messenger\Application\Ports\Moderation\HeldMessageReports;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Application\Ports\Notifications\CategoryRegistry;
use Messenger\Application\Ports\Platform\LifecycleSchoolDirectory;
use Messenger\Application\Ports\Platform\SettingsPort;
use Messenger\Application\Ports\Platform\TombstoneRetention;
use Messenger\Application\Ports\School\ClassTeachingReader;
use Messenger\Application\Ports\School\JournalStudentReader;
use Messenger\Application\Ports\School\SchoolClassReader;
use Messenger\Domain\Models\BridgeEvent;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Clients\Academy\HttpClubReaders;
use Messenger\Infrastructure\Clients\Moderation\HttpActiveComplaintReader;
use Messenger\Infrastructure\Clients\Moderation\HttpHeldMessageReports;
use Messenger\Infrastructure\Clients\Moderation\HttpPrescreenGate;
use Messenger\Infrastructure\Erasure\MessengerErasureHandler;
use Messenger\Infrastructure\Lifecycle\BridgeEventRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\ChannelMetaRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\HeldMessageRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\MessengerRetentionHoldReader;
use Messenger\Infrastructure\Lifecycle\ModerationRecordRetentionPolicy;
use Messenger\Infrastructure\MessengerServiceBindings;
use Messenger\Infrastructure\Tenancy\MessengerTenantSqlExemption;
use Messenger\Infrastructure\Unavailable\IdentityAccountFacts;
use Messenger\Infrastructure\Unavailable\IdentityParentRelationshipReader;
use Messenger\Infrastructure\Unavailable\IdentitySchoolMembershipReader;
use Messenger\Infrastructure\Unavailable\IdentityStudentAgeReader;
use Messenger\Infrastructure\Unavailable\NotificationsCategoryRegistry;
use Messenger\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory;
use Messenger\Infrastructure\Unavailable\PlatformSettingsPort;
use Messenger\Infrastructure\Unavailable\PlatformTombstoneRetention;
use Messenger\Infrastructure\Unavailable\SchoolClassTeachingReader;
use Messenger\Infrastructure\Unavailable\SchoolJournalStudentReader;
use Messenger\Infrastructure\Unavailable\SchoolSchoolClassReader;
use Messenger\Presentation\Http\Middleware\BlockPackageRoutes;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class MessengerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $modulePath = dirname(__DIR__);
        $this->mergeConfigFrom(path: $modulePath.'/config/messenger.php', key: 'messenger');
        $this->mergeConfigFrom(path: $modulePath.'/config/chatom.php', key: 'chatom');

        MessengerServiceBindings::register(app: $this->app);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new MessengerTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(self::class, 'msg_channel_meta', 'msg_moderation_records', 'msg_policies');
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $this->app->make(abstract: Registrar::class)
            ->aliasMiddleware(name: 'messenger.block_chatom_routes', class: BlockPackageRoutes::class);

        $registry = $this->app->make(LifecycleRegistrar::class);
        $this->app->make(RetentionReaderRegistrar::class)->register(id: 'community.messenger.retention_hold', readerClass: MessengerRetentionHoldReader::class, factory: fn () => $this->app->make(MessengerRetentionHoldReader::class));
        $registry->register(model: ChannelMeta::class, policy: ChannelMetaRetentionPolicy::class);
        $registry->register(model: HeldMessage::class, policy: HeldMessageRetentionPolicy::class);
        $registry->register(model: ModerationRecord::class, policy: ModerationRecordRetentionPolicy::class);
        $registry->register(model: BridgeEvent::class, policy: BridgeEventRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'msg_host',
            handler: MessengerErasureHandler::class,
            models: [ChannelMeta::class, HeldMessage::class, ModerationRecord::class, BridgeEvent::class],
        );
    }

    /** A2.5: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(ClubLeadership::class, fn (): ClubLeadership => $this->academyReaders());
        $this->app->bind(ClubMembershipReader::class, fn (): ClubMembershipReader => $this->academyReaders());
        $this->app->bind(JournalStudentReader::class, SchoolJournalStudentReader::class);
        $this->app->bind(ParentRelationshipReader::class, IdentityParentRelationshipReader::class);
        $this->app->bind(SchoolMembershipReader::class, IdentitySchoolMembershipReader::class);
        $this->app->bind(StudentAgeReader::class, IdentityStudentAgeReader::class);
        $this->app->bind(ClassTeachingReader::class, SchoolClassTeachingReader::class);
        $this->app->bind(SchoolClassReader::class, SchoolSchoolClassReader::class);
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(PrescreenGate::class, fn (): PrescreenGate => new HttpPrescreenGate($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(LifecycleSchoolDirectory::class, PlatformLifecycleSchoolDirectory::class);
        $this->app->bind(ActiveComplaintReader::class, fn (): ActiveComplaintReader => new HttpActiveComplaintReader($this->moderationClient(), $this->moderationContext(), $this->app->make(TenantContext::class)));
        $this->app->bind(CategoryRegistry::class, NotificationsCategoryRegistry::class);
        $this->app->bind(TombstoneRetention::class, PlatformTombstoneRetention::class);
        $this->app->bind(AccountFacts::class, IdentityAccountFacts::class);
        $this->app->bind(HeldMessageReports::class, fn (): HeldMessageReports => new HttpHeldMessageReports($this->moderationClient(), $this->moderationContext()));
    }

    /** C5.1: wire client of the moderation owner (COMMUNITY_MODERATION_URL/_CREDENTIAL); an unset endpoint fails closed. */
    /** C3.1: academy club readers (COMMUNITY_ACADEMY_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function academyReaders(): HttpClubReaders
    {
        $secret = getenv('COMMUNITY_ACADEMY_CREDENTIAL');
        $url = getenv('COMMUNITY_ACADEMY_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('community.academy', 'academy', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }
        $client = new WireClient(new ContractCatalog($this->moderationContractsDir()), new OwnerEndpoint('community', 'academy', $url, $secret, $testing));
        $context = static fn (string $purpose, ?string $schoolId): CallContext => new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => 'school', 'owner' => 'academy', 'id' => $schoolId, 'purpose' => $purpose],
        );

        return new HttpClubReaders($client, $context, $this->app->make(TenantContext::class));
    }

    private function moderationClient(): WireClient
    {
        $secret = getenv('COMMUNITY_MODERATION_CREDENTIAL');
        $url = getenv('COMMUNITY_MODERATION_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('community.moderation', 'moderation', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(
            new ContractCatalog($this->moderationContractsDir()),
            new OwnerEndpoint('community', 'moderation', $url, $secret, $testing),
        );
    }

    /** @return \Closure(string, ?string): CallContext school scope of the object, platform scope without a school */
    private function moderationContext(): \Closure
    {
        return static fn (string $purpose, ?string $schoolId): CallContext => new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $schoolId, 'purpose' => $purpose],
        );
    }

    private function moderationContractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';
        if (is_dir($candidate.'/_shared')) {
            return $candidate;
        }

        return dirname(__DIR__, 4).'/contracts';
    }
}
