<?php

declare(strict_types=1);

namespace Moderation;

use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Illuminate\Support\ServiceProvider;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentTaskReader;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;
use Moderation\Application\Ports\Identity\SchoolPermissionReader;
use Moderation\Application\Ports\Notifications\CategoryRegistry;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Ports\Platform\DataLifecycleRegistry;
use Moderation\Application\Ports\Platform\SettingsPort;
use Moderation\Application\Ports\PrescreenPortAdapter;
use Moderation\Application\Ports\SanctionGateAdapter;
use Moderation\Application\Ports\School\PlatformBanStaffMembership;
use Moderation\Application\Ports\School\PrescreenPort;
use Moderation\Application\Ports\School\SanctionGate;
use Moderation\Application\Ports\School\SchoolStaffDirectory;
use Moderation\Application\Ports\School\TeachingSanctionReader;
use Moderation\Application\Ports\TeachingSanctionReaderAdapter;
use Moderation\Application\Prescreen\PrescreenAdapter;
use Moderation\Application\Queue\ModerationQueueService;
use Moderation\Contracts\ActiveComplaintReader;
use Moderation\Contracts\ModerationQueue;
use Moderation\Contracts\PrescreenGate;
use Moderation\Contracts\SchoolModerationAnalyticsReader;
use Moderation\Domain\Fsm\AppealMachine;
use Moderation\Domain\Fsm\ComplaintMachine;
use Moderation\Domain\Fsm\SanctionMachine;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Infrastructure\Composition\OwnerAdmission;
use Moderation\Infrastructure\Erasure\ModerationErasureHandler;
use Moderation\Infrastructure\Files\ReportAttachmentVisibility;
use Moderation\Infrastructure\Lifecycle\ModerationRetentionHoldReader;
use Moderation\Infrastructure\Tenancy\ModerationTenantSqlExemption;
use Moderation\Infrastructure\Unavailable\AiAgentRunner;
use Moderation\Infrastructure\Unavailable\AiAgentTaskReader;
use Moderation\Infrastructure\Unavailable\AiCrisisDetectionParser;
use Moderation\Infrastructure\Unavailable\AiCrisisReporter;
use Moderation\Infrastructure\Unavailable\CommerceEntitlementPort;
use Moderation\Infrastructure\Unavailable\IdentityPlatformModerationReader;
use Moderation\Infrastructure\Unavailable\IdentityPrivacyReviewAuthority;
use Moderation\Infrastructure\Unavailable\IdentitySchoolPermissionReader;
use Moderation\Infrastructure\Unavailable\NotificationsCategoryRegistry;
use Moderation\Infrastructure\Unavailable\PlatformAuditReadFeed;
use Moderation\Infrastructure\Unavailable\PlatformDataLifecycleRegistry;
use Moderation\Infrastructure\Unavailable\PlatformSettingsPort;
use Moderation\Infrastructure\Unavailable\SchoolPlatformBanStaffMembership;
use Moderation\Infrastructure\Unavailable\SchoolSchoolStaffDirectory;

final class ModerationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $this->app->scoped(abstract: PrescreenGate::class, concrete: PrescreenAdapter::class);
        $this->app->scoped(abstract: ModerationQueue::class, concrete: ModerationQueueService::class);
        $this->app->scoped(abstract: SanctionGate::class, concrete: SanctionGateAdapter::class);
        $this->app->scoped(abstract: PrescreenPort::class, concrete: PrescreenPortAdapter::class);
        $this->app->scoped(abstract: TeachingSanctionReader::class, concrete: TeachingSanctionReaderAdapter::class);
        $this->app->bind(abstract: SchoolModerationAnalyticsReader::class, concrete: Infrastructure\SchoolModerationAnalyticsEloquentReader::class);
        $this->app->scoped(abstract: ActiveComplaintReader::class, concrete: ModerationRetentionHoldReader::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new ModerationTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(self::class, 'mod_sanctions', 'mod_held_content', 'mod_reports');
        $this->app->make(AttachmentRegistrar::class)->register(
            attachableType: Report::class,
            visibility: function () {
                OwnerAdmission::require('moderation.files.report_visibility');

                return $this->app->make(ReportAttachmentVisibility::class);
            },
        );

        $machines = $this->app->make(StateMachineRegistrar::class);
        $machines->register(subjectType: 'mod_complaint', modelClass: Report::class, edges: $this->app->make(ComplaintMachine::class)->transitions());
        $machines->register(subjectType: 'mod_sanction', modelClass: Sanction::class, edges: $this->app->make(SanctionMachine::class)->transitions());
        $machines->register(subjectType: 'mod_appeal', modelClass: Appeal::class, edges: $this->app->make(AppealMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'mod_complaint', edge: 'sanctions.report', transitionFactory: fn () => $this->app->make(ComplaintMachine::class)->creation());
        $machines->registerCreation(subjectType: 'mod_sanction', edge: 'sanctions.issue', transitionFactory: fn () => $this->app->make(SanctionMachine::class)->creation());
        $machines->registerCreation(subjectType: 'mod_appeal', edge: 'sanctions.appeal_submit', transitionFactory: fn () => $this->app->make(AppealMachine::class)->creation());

        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        $this->app->make(RetentionReaderRegistrar::class)->register(id: 'moderation.retention_hold', readerClass: ModerationRetentionHoldReader::class, factory: fn () => $this->app->make(ModerationRetentionHoldReader::class));
        $registry->registerErasure(
            contour: 'mod_host',
            handler: ModerationErasureHandler::class,
            models: [Report::class, Sanction::class, Appeal::class],
            retentionBasis: 'DP-08 §2.2: юридически значимая история модерации удерживается до истечения срока.',
        );
    }

    /** A2.4: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(AgentRunner::class, AiAgentRunner::class);
        $this->app->bind(AgentTaskReader::class, AiAgentTaskReader::class);
        $this->app->bind(CrisisDetectionParser::class, AiCrisisDetectionParser::class);
        $this->app->bind(CrisisReporter::class, AiCrisisReporter::class);
        $this->app->bind(EntitlementPort::class, CommerceEntitlementPort::class);
        $this->app->bind(PrivacyReviewAuthority::class, IdentityPrivacyReviewAuthority::class);
        $this->app->bind(AuditReadFeed::class, PlatformAuditReadFeed::class);
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(SchoolPermissionReader::class, IdentitySchoolPermissionReader::class);
        $this->app->bind(DataLifecycleRegistry::class, PlatformDataLifecycleRegistry::class);
        $this->app->bind(CategoryRegistry::class, NotificationsCategoryRegistry::class);
        $this->app->bind(PlatformBanStaffMembership::class, SchoolPlatformBanStaffMembership::class);
        $this->app->bind(SchoolStaffDirectory::class, SchoolSchoolStaffDirectory::class);
        $this->app->bind(PlatformModerationReader::class, IdentityPlatformModerationReader::class);
    }
}
