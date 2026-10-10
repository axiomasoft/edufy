<?php

declare(strict_types=1);

namespace Analytics;

use Analytics\Application\Daily\SchoolAnalyticsJob;
use Analytics\Application\Digest\DigestSubscriber;
use Analytics\Application\Digest\ParentDigestProjector;
use Analytics\Application\Ports\Ai\AtRiskStudentsReader;
use Analytics\Application\Ports\Ai\ParentDigestArtifactReader;
use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use Analytics\Application\Ports\Identity\ParentRelationshipReader;
use Analytics\Application\Ports\Identity\SchoolMembershipReader;
use Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader;
use Analytics\Application\Ports\Platform\DataLifecycleRegistry;
use Analytics\Application\Ports\Platform\LifecycleSchoolDirectory;
use Analytics\Application\Ports\Platform\SettingsPort;
use Analytics\Application\Ports\Platform\TombstoneRetention;
use Analytics\Application\Ports\Public\EnrollmentFunnelReader;
use Analytics\Application\Sources\AiCoreSource;
use Analytics\Application\Sources\BillingSource;
use Analytics\Application\Sources\JournalSource;
use Analytics\Application\Sources\ModerationSource;
use Analytics\Application\Sources\ShowcaseSource;
use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Domain\Models\ParentDigest;
use Analytics\Domain\Policies\ParentDigestPolicy;
use Analytics\Domain\Policies\SchoolAnalyticsPolicy;
use Analytics\Infrastructure\Erasure\ParentDigestErasureHandler;
use Analytics\Infrastructure\Government\GovernmentSchoolFactsReader;
use Analytics\Infrastructure\Lifecycle\ParentDigestRetentionPolicy;
use Analytics\Infrastructure\Unavailable\AiAtRiskStudentsReader;
use Analytics\Infrastructure\Unavailable\AiParentDigestArtifactReader;
use Analytics\Infrastructure\Unavailable\CommerceCreditAccountResolver;
use Analytics\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use Analytics\Infrastructure\Unavailable\IdentityParentRelationshipReader;
use Analytics\Infrastructure\Unavailable\IdentitySchoolMembershipReader;
use Analytics\Infrastructure\Unavailable\ModerationSchoolModerationAnalyticsReader;
use Analytics\Infrastructure\Unavailable\PlatformDataLifecycleRegistry;
use Analytics\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory;
use Analytics\Infrastructure\Unavailable\PlatformSettingsPort;
use Analytics\Infrastructure\Unavailable\PlatformTombstoneRetention;
use Analytics\Infrastructure\Unavailable\PublicEnrollmentFunnelReader;
use Analytics\Presentation\Console\BackfillCommand;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Illuminate\Support\ServiceProvider;

final class AnalyticsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $this->app->scoped(ParentDigestProjector::class, ParentDigestProjector::class);
        $this->app->bind(GovernmentSchoolFacts::class, GovernmentSchoolFactsReader::class);
        $this->app->scoped(DigestSubscriber::class, DigestSubscriber::class);
        $this->app->scoped(SchoolAnalyticsJob::class, SchoolAnalyticsJob::class);
        $this->app->scoped(JournalSource::class, JournalSource::class);
        $this->app->scoped(ModerationSource::class, ModerationSource::class);
        $this->app->scoped(BillingSource::class, BillingSource::class);
        $this->app->scoped(ShowcaseSource::class, ShowcaseSource::class);
        $this->app->scoped(AiCoreSource::class, AiCoreSource::class);
        $this->app->scoped(ParentDigestPolicy::class, ParentDigestPolicy::class);
        $this->app->scoped(SchoolAnalyticsPolicy::class, SchoolAnalyticsPolicy::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(self::class, 'jrn_parent_digest');
        $modulePath = dirname(__DIR__);

        $this->commands([BackfillCommand::class]);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        $registry->register(model: ParentDigest::class, policy: ParentDigestRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'jrn_parent_digest',
            handler: ParentDigestErasureHandler::class,
            models: [ParentDigest::class],
        );
    }

    /** A2.5: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(LifecycleSchoolDirectory::class, PlatformLifecycleSchoolDirectory::class);
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(ParentDigestArtifactReader::class, AiParentDigestArtifactReader::class);
        $this->app->bind(ParentRelationshipReader::class, IdentityParentRelationshipReader::class);
        $this->app->bind(AtRiskStudentsReader::class, AiAtRiskStudentsReader::class);
        $this->app->bind(CreditAccountResolver::class, CommerceCreditAccountResolver::class);
        $this->app->bind(CreditLedgerQuery::class, CommerceCreditLedgerQuery::class);
        $this->app->bind(SchoolModerationAnalyticsReader::class, ModerationSchoolModerationAnalyticsReader::class);
        $this->app->bind(EnrollmentFunnelReader::class, PublicEnrollmentFunnelReader::class);
        $this->app->bind(SchoolMembershipReader::class, \Analytics\Infrastructure\Authorization\LocalSchoolMembershipReader::class);
        $this->app->bind(DataLifecycleRegistry::class, PlatformDataLifecycleRegistry::class);
        $this->app->bind(TombstoneRetention::class, PlatformTombstoneRetention::class);
    }
}
