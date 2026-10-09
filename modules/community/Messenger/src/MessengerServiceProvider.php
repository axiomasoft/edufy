<?php

declare(strict_types=1);

namespace Messenger;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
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
use Messenger\Infrastructure\Erasure\MessengerErasureHandler;
use Messenger\Infrastructure\Lifecycle\BridgeEventRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\ChannelMetaRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\HeldMessageRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\MessengerRetentionHoldReader;
use Messenger\Infrastructure\Lifecycle\ModerationRecordRetentionPolicy;
use Messenger\Infrastructure\MessengerServiceBindings;
use Messenger\Infrastructure\Tenancy\MessengerTenantSqlExemption;
use Messenger\Infrastructure\Unavailable\AcademyClubLeadership;
use Messenger\Infrastructure\Unavailable\AcademyClubMembershipReader;
use Messenger\Infrastructure\Unavailable\IdentityAccountFacts;
use Messenger\Infrastructure\Unavailable\IdentityParentRelationshipReader;
use Messenger\Infrastructure\Unavailable\IdentitySchoolMembershipReader;
use Messenger\Infrastructure\Unavailable\IdentityStudentAgeReader;
use Messenger\Infrastructure\Unavailable\ModerationActiveComplaintReader;
use Messenger\Infrastructure\Unavailable\ModerationHeldMessageReports;
use Messenger\Infrastructure\Unavailable\ModerationPrescreenGate;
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
        $this->app->bind(ClubLeadership::class, AcademyClubLeadership::class);
        $this->app->bind(ClubMembershipReader::class, AcademyClubMembershipReader::class);
        $this->app->bind(JournalStudentReader::class, SchoolJournalStudentReader::class);
        $this->app->bind(ParentRelationshipReader::class, IdentityParentRelationshipReader::class);
        $this->app->bind(SchoolMembershipReader::class, IdentitySchoolMembershipReader::class);
        $this->app->bind(StudentAgeReader::class, IdentityStudentAgeReader::class);
        $this->app->bind(ClassTeachingReader::class, SchoolClassTeachingReader::class);
        $this->app->bind(SchoolClassReader::class, SchoolSchoolClassReader::class);
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(PrescreenGate::class, ModerationPrescreenGate::class);
        $this->app->bind(LifecycleSchoolDirectory::class, PlatformLifecycleSchoolDirectory::class);
        $this->app->bind(ActiveComplaintReader::class, ModerationActiveComplaintReader::class);
        $this->app->bind(CategoryRegistry::class, NotificationsCategoryRegistry::class);
        $this->app->bind(TombstoneRetention::class, PlatformTombstoneRetention::class);
        $this->app->bind(AccountFacts::class, IdentityAccountFacts::class);
        $this->app->bind(HeldMessageReports::class, ModerationHeldMessageReports::class);
    }
}
