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
use Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader;
use Analytics\Application\Ports\Platform\DataLifecycleRegistry;
use Analytics\Application\Ports\Platform\LifecycleSchoolDirectory;
use Analytics\Application\Ports\Platform\SettingsPort;
use Analytics\Application\Ports\Platform\TombstoneRetention;
use Analytics\Application\Ports\Public\EnrollmentFunnelReader;
use Analytics\Application\Ports\School\SchoolMembershipReader;
use Analytics\Application\Sources\AiCoreSource;
use Analytics\Application\Sources\BillingSource;
use Analytics\Application\Sources\JournalSource;
use Analytics\Application\Sources\ModerationSource;
use Analytics\Application\Sources\ShowcaseSource;
use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Contracts\GovernmentSchoolFactsFeed;
use Analytics\Contracts\SchoolFactsPublication;
use Analytics\Domain\Models\ParentDigest;
use Analytics\Domain\Policies\ParentDigestPolicy;
use Analytics\Domain\Policies\SchoolAnalyticsPolicy;
use Analytics\Infrastructure\Authorization\LocalSchoolMembershipReader;
use Analytics\Infrastructure\Clients\Commerce\HttpCreditLedger;
use Analytics\Infrastructure\Clients\Commerce\HttpSchoolCreditActivity;
use Analytics\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Analytics\Infrastructure\Clients\Moderation\HttpSchoolModerationAnalyticsReader;
use Analytics\Infrastructure\Erasure\ParentDigestErasureHandler;
use Analytics\Infrastructure\Government\GovernmentSchoolFactsFeedReader;
use Analytics\Infrastructure\Government\GovernmentSchoolFactsReader;
use Analytics\Infrastructure\Lifecycle\ParentDigestRetentionPolicy;
use Analytics\Infrastructure\Lifecycle\SchoolDataLifecycleRegistry;
use Analytics\Infrastructure\Lifecycle\SchoolOrgLifecycleDirectory;
use Analytics\Infrastructure\Messaging\SchoolFactsPublisher;
use Analytics\Infrastructure\Settings\PolicySnapshotSettings;
use Analytics\Infrastructure\Unavailable\AiAtRiskStudentsReader;
use Analytics\Infrastructure\Unavailable\AiParentDigestArtifactReader;
use Analytics\Infrastructure\Unavailable\CommerceCreditAccountResolver;
use Analytics\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use Analytics\Infrastructure\Unavailable\PlatformTombstoneRetention;
use Analytics\Infrastructure\Unavailable\PublicEnrollmentFunnelReader;
use Analytics\Presentation\Console\BackfillCommand;
use Analytics\Presentation\Console\ObserveSchoolFactSourcesCommand;
use Analytics\Presentation\Console\ReplaySchoolFactsCommand;
use Analytics\Presentation\Internal\GovernmentSchoolFactsWireHandlers;
use Analytics\Presentation\Internal\SchoolFactsHandlers;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Illuminate\Support\ServiceProvider;
use SchoolOrg\SchoolOrgServiceProvider;

final class AnalyticsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/billing.php', 'analytics.billing');
        $this->registerUnavailableAdapters();
        $this->app->scoped(ParentDigestProjector::class, ParentDigestProjector::class);
        $this->app->bind(GovernmentSchoolFacts::class, GovernmentSchoolFactsReader::class);
        $this->app->bind(GovernmentSchoolFactsFeed::class, GovernmentSchoolFactsFeedReader::class);
        $this->app->bind(SchoolFactsPublication::class, SchoolFactsPublisher::class);
        // school.government_school_facts.* served by Analytics on the school wire boundary (registry owned by SchoolOrg).
        $this->callAfterResolving(SchoolOrgServiceProvider::WIRE_HANDLERS, function (HandlerRegistry $handlers): void {
            $handlers->bind('school.facts.read', fn (OperationRequest $r): HandlerResult => $this->app->make(SchoolFactsHandlers::class)->read($r));
            $facts = fn (): GovernmentSchoolFactsWireHandlers => $this->app->make(GovernmentSchoolFactsWireHandlers::class);
            $handlers->bind('school.government_school_facts.daily_facts', fn (OperationRequest $r): HandlerResult => $facts()->dailyFacts($r));
            $handlers->bind('school.government_school_facts.academic_year_on', fn (OperationRequest $r): HandlerResult => $facts()->academicYearOn($r));
            $handlers->bind('school.government_school_facts.contingent_counts', fn (OperationRequest $r): HandlerResult => $facts()->contingentCounts($r));
            $handlers->bind('school.government_school_facts.report_counts', fn (OperationRequest $r): HandlerResult => $facts()->reportCounts($r));
        });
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
        $this->app->make(TenantSqlWriteOwnerRegistry::class)->register(SchoolFactsPublisher::class, 'publish');
        $modulePath = dirname(__DIR__);

        $this->commands([BackfillCommand::class, ReplaySchoolFactsCommand::class, ObserveSchoolFactSourcesCommand::class]);

        // the module's console commands and schedules belong to the school service (as Platform's do in its own).
        if (is_file($modulePath.'/routes/console.php')) {
            require $modulePath.'/routes/console.php';
        }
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

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(LifecycleSchoolDirectory::class, SchoolOrgLifecycleDirectory::class); // C1.1: SchoolOrg directory after B4.2
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(ParentDigestArtifactReader::class, AiParentDigestArtifactReader::class);
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->identityParentClient(), $this->identityParentContext()));
        $this->app->bind(AtRiskStudentsReader::class, AiAtRiskStudentsReader::class);
        $this->app->bind(CreditAccountResolver::class, fn (): CreditAccountResolver => $this->commerceActivity() ?? new CommerceCreditAccountResolver);
        $this->app->bind(CreditLedgerQuery::class, fn (): CreditLedgerQuery => $this->commerceActivity() ?? new CommerceCreditLedgerQuery);
        $this->app->bind(SchoolModerationAnalyticsReader::class, fn (): SchoolModerationAnalyticsReader => new HttpSchoolModerationAnalyticsReader($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(EnrollmentFunnelReader::class, PublicEnrollmentFunnelReader::class);
        $this->app->bind(SchoolMembershipReader::class, LocalSchoolMembershipReader::class);
        $this->app->bind(DataLifecycleRegistry::class, SchoolDataLifecycleRegistry::class); // C1.1: school-local after B4.2
        $this->app->bind(TombstoneRetention::class, PlatformTombstoneRetention::class);
    }

    private function commerceActivity(): HttpSchoolCreditActivity|HttpCreditLedger|null
    {
        if (config('analytics.billing.enabled', false) !== false) {
            return $this->billingClient();
        }
        $url = getenv('SCHOOL_COMMERCE_URL');
        $secret = getenv('SCHOOL_COMMERCE_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }

        return new HttpSchoolCreditActivity(new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint(
            'school', 'commerce', $url, $secret, ! $this->app->environment('production'),
        )), $this->app->make(TenantContext::class));
    }

    /** Prepared owner reads only; a flag and catalog approval cannot replace P4.10 production ACCEPT. */
    private function billingClient(): HttpCreditLedger
    {
        if (! $this->app->environment('local', 'testing')) {
            throw new CapabilityUnavailable('school.billing.consumer', 'school', 'p410_acceptance_required');
        }
        ServiceCatalog::requireCapability('school.billing.consumer', 'school');
        if ((ServiceCatalog::read('capabilities.json')['capabilities']['school.billing.consumer']['owner'] ?? null) !== 'school') {
            throw new CapabilityUnavailable('school.billing.consumer', 'school', 'billing_approval_owner_mismatch');
        }
        $url = config('analytics.billing.url');
        $credential = config('analytics.billing.credential', []);
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;
        $operations = is_array($credential) ? ($credential['operations'] ?? null) : null;
        if (is_array($operations)) {
            sort($operations);
        }
        if (config('analytics.billing.enabled') !== true || ! is_string($url)
            || filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || ! is_string($secret) || strlen(trim($secret)) < 32
            || ($credential['caller'] ?? null) !== 'school' || ($credential['owner'] ?? null) !== 'commerce'
            || $operations !== ['commerce.credit_accounts.resolve', 'commerce.ledger.read']) {
            throw new CapabilityUnavailable('school.billing.consumer', 'school', 'billing_configuration_incomplete');
        }

        return new HttpCreditLedger($this->app->makeWith(WireClient::class, [
            'catalog' => new ContractCatalog($this->contractsDir()),
            'endpoint' => new OwnerEndpoint('school', 'commerce', $url, $secret, testing: true),
        ]), $this->app->make(TenantContext::class));
    }

    /** wire client of the moderation owner (SCHOOL_MODERATION_URL/_CREDENTIAL); an unset endpoint fails closed. */
    private function moderationClient(): WireClient
    {
        $secret = getenv('SCHOOL_MODERATION_CREDENTIAL');
        $url = getenv('SCHOOL_MODERATION_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.moderation', 'moderation', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(
            new ContractCatalog($this->contractsDir()),
            new OwnerEndpoint('school', 'moderation', $url, $secret, $testing),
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

    /** wire client of the identity owner (SCHOOL_IDENTITY_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function identityParentClient(): WireClient
    {
        $secret = getenv('SCHOOL_IDENTITY_CREDENTIAL');
        $url = getenv('SCHOOL_IDENTITY_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.identity', 'identity', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('i', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('school', 'identity', $url, $secret, $testing));
    }

    /** @return \Closure(string): CallContext */
    private function identityParentContext(): \Closure
    {
        return static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose]);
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

        return dirname(__DIR__, 4).'/contracts';
    }
}
