<?php

declare(strict_types=1);

namespace Government\Infrastructure\Providers;

use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Settings\ScopeAncestryLeases;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Outbox\InboxDeduplicator;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Government\Application\Ministry\MinistryJurisdictionEvaluator;
use Government\Application\Ports\Files\PreparedAttachments;
use Government\Application\Ports\Files\ReplaceAttachments;
use Government\Application\Ports\Files\ResolveDownload;
use Government\Application\Ports\Files\StoreGeneratedFile;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Application\Ports\Moderation\CurrentPrescreen;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Application\Ports\Platform\RetentionDays;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Ports\School\PrescreenPort;
use Government\Application\Ports\School\SchoolReader;
use Government\Application\Reporting\SchoolFactsBackfill;
use Government\Application\SchoolFacts\SchoolFactInputs;
use Government\Application\Vetting\DocumentaryApplicantAuthorityPort;
use Government\Application\Vetting\DocumentaryAttachmentStagePort;
use Government\Application\Vetting\DocumentaryReviewerAdmission;
use Government\Application\Vetting\MinistryVettingProcessHandler;
use Government\Application\Vetting\ReviewerAdmission;
use Government\Application\Vetting\ReviewerPreparation;
use Government\Application\Vetting\UnavailableDocumentaryApplicantAuthority;
use Government\Application\Vetting\UnavailableDocumentaryAttachmentStage;
use Government\Application\Vetting\VettingClock;
use Government\Application\Vetting\VettingOwnerReads;
use Government\Contracts\MinistryJurisdiction;
use Government\Contracts\MinistryVettingProcess;
use Government\Contracts\PreparedFileBinding;
use Government\Contracts\TerritoryReader;
use Government\Contracts\VettingExecutionAdmissionPort;
use Government\Contracts\VettingOwnerFacts;
use Government\Domain\Authorization\MinistryContextualRoleGrantSource;
use Government\Domain\Fsm\MinistryVettingMachine;
use Government\Domain\Lifecycle\GovShowcaseLifecycleVerdict;
use Government\Domain\Lifecycle\MinistryStaffRetentionHandler;
use Government\Domain\Ministry\Jobs\ExpireMinistryMembershipsJob;
use Government\Domain\Models\Country;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Domain\Models\Region;
use Government\Domain\Reporting\AnnualReportHeadPublication;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Domain\Reporting\GovernmentAnnualReportSource;
use Government\Domain\Reporting\GovernmentReportingSourceSessionPort;
use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Reporting\Services\ContingentSnapshotExporter;
use Government\Domain\Reporting\UnavailableAnnualReportSource;
use Government\Domain\Reporting\UnavailableGovernmentReportingSourceSessionPort;
use Government\Domain\Showcase\GovSourceRegistry;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Government\Domain\Showcase\Listeners\RecalculateOnJurisdictionChange;
use Government\Domain\Showcase\Services\AggregateSuppressor;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Government\Infrastructure\Authorization\LocalMinistryAuthorization;
use Government\Infrastructure\Authorization\MinistryGrantSource;
use Government\Infrastructure\Authorization\MinistryPanelProvider;
use Government\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Government\Infrastructure\Clients\Files\HttpFilesResolveDownload;
use Government\Infrastructure\Clients\Files\HttpFilesStoreGeneratedFile;
use Government\Infrastructure\Clients\Files\ReviewerPrepareClient;
use Government\Infrastructure\Clients\Identity\HttpIdentityAccountReader;
use Government\Infrastructure\Clients\Identity\ReviewerPrincipalValidator;
use Government\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Government\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Government\Infrastructure\Composition\GovernmentOperations;
use Government\Infrastructure\Composition\VettingExecutionAdmission;
use Government\Infrastructure\EloquentTerritoryReader;
use Government\Infrastructure\Files\K2Binding;
use Government\Infrastructure\Files\MinistryVerificationAttachable;
use Government\Infrastructure\Messaging\SchoolFactsConsumer;
use Government\Infrastructure\SchoolFacts\DeliveredGovernmentSchoolFacts;
use Government\Infrastructure\SchoolFacts\LocalGovernmentSchoolFacts;
use Government\Infrastructure\Settings\PolicySnapshotSettings;
use Government\Infrastructure\Settings\SnapshotRetentionDays;
use Government\Infrastructure\Tenancy\AnnualJurisdictionSqlExemption;
use Government\Infrastructure\Time\SystemVettingClock;
use Government\Infrastructure\Vetting\MinistryVerificationRetainHandler;
use Government\Presentation\Console\BackfillSchoolFactsCommand;
use Government\Presentation\Console\DispatchAnnualContingentCommand;
use Government\Presentation\Console\DispatchDailyStatsCommand;
use Government\Presentation\Console\WorkAnnualContingentCommand;
use Government\Presentation\Console\WorkDailyStatsCommand;
use Government\Presentation\Internal\ReferenceWireHandlers;
use Government\Presentation\Internal\ReviewerAdmissionHandlers;
use Government\Presentation\Internal\TenantDirectoryHandlers;
use Government\Presentation\Internal\VisibilityWireHandlers;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Opis\JsonSchema\Validator;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class GovernmentServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/lifecycle-school-directory.php', 'government.lifecycle_school_directory');
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new AnnualJurisdictionSqlExemption);
        $this->registerWire();
        $this->app->bind(PreparedFileBinding::class, K2Binding::class);
        $this->registerUnavailableAdapters();
        $pending = GovernmentOperations::pending();
        // Global callbacks run before Laravel's typed callback is_subclass_of lookup.
        $this->app->beforeResolving(static function (string $target) use ($pending): void {
            if (isset($pending[$target])) {
                GovernmentAdmission::require($pending[$target]);
            }
        });
        $this->app->bind(MinistryVettingProcess::class, MinistryVettingProcessHandler::class);
        $this->app->bind(abstract: VettingExecutionAdmissionPort::class, concrete: VettingExecutionAdmission::class);
        $this->app->singleton(VettingClock::class, SystemVettingClock::class);
        $this->app->bindIf(DocumentaryApplicantAuthorityPort::class, UnavailableDocumentaryApplicantAuthority::class);
        $this->app->bindIf(DocumentaryAttachmentStagePort::class, UnavailableDocumentaryAttachmentStage::class);
        $this->app->scoped(DocumentaryReviewerAdmission::class);
        $this->app->scoped(VettingOwnerReads::class);
        $this->app->alias(VettingOwnerReads::class, VettingOwnerFacts::class);
        $this->app->singleton(MinistryContextualRoleGrantSource::class);
        $this->app->singleton(MinistryGrantSource::class);
        $this->app->register(MinistryPanelProvider::class);
        $this->app->bind(abstract: MinistryJurisdiction::class, concrete: MinistryJurisdictionEvaluator::class);
        $this->app->bind(abstract: TerritoryReader::class, concrete: EloquentTerritoryReader::class);
        $this->app->singleton(GovSourceRegistry::class);
        $this->app->scoped(JurisdictionFilter::class);
        $this->app->scoped(AggregateSuppressor::class);
        $this->app->scoped(MinistryDashboardBuilder::class);
        $this->app->scoped(RebuildMinistryStatsDailyJob::class);
        $this->app->scoped(RecalculateOnJurisdictionChange::class);
        $this->app->singleton(PayloadSchemaValidator::class, fn (): PayloadSchemaValidator => new PayloadSchemaValidator(validator: new Validator));
        $this->app->scoped(ContingentSnapshotBuilder::class);
        $this->app->scoped(ContingentSnapshotExporter::class);
        $this->app->scoped(BuildAnnualContingentSnapshotJob::class);
        $this->app->bindIf(GovernmentReportingSourceSessionPort::class, UnavailableGovernmentReportingSourceSessionPort::class);
        $this->app->scoped(GovernmentAnnualReportSource::class);
        $this->app->scoped(AnnualReportHeadPublication::class);
        $this->app->bind(AnnualReportSource::class, UnavailableAnnualReportSource::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([DispatchDailyStatsCommand::class, WorkDailyStatsCommand::class, DispatchAnnualContingentCommand::class, WorkAnnualContingentCommand::class, BackfillSchoolFactsCommand::class]);
        }
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(ScopeAncestryLeases::class)->register(static::class, 'org_regions', 'region', ['country_id', 'region_id', 'network_id', 'type_id']);
        $machines = $this->app->make(StateMachineRegistrar::class);
        $machine = $this->app->make(MinistryVettingMachine::class);
        $machines->register(subjectType: 'gov_vetting', modelClass: MinistryStaffVerification::class, edges: $machine->transitions());
        $machines->registerCreation(subjectType: 'gov_vetting', edge: 'gov_vetting.submit', transitionFactory: fn () => $this->app->make(MinistryVettingMachine::class)->creation());
        $machines->register(subjectType: 'gov_membership', modelClass: MinistryStaff::class, edges: $machine->membershipTransitions(), carrier: $machine->membershipCarrier());
        $this->app->make(AttachmentRegistrar::class)->register(attachableType: MinistryStaffVerification::class, visibility: function () {
            GovernmentAdmission::require('government.files.verification_visibility');

            return $this->app->make(MinistryVerificationAttachable::class);
        });
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('edufy:outbox:sweep')->everyMinute()->withoutOverlapping();
            $schedule->command('government:daily-stats:dispatch')->dailyAt('03:00')->timezone('UTC')->withoutOverlapping();
            $schedule->job(ExpireMinistryMembershipsJob::class)->daily()->withoutOverlapping();
        });
        Relation::morphMap([
            'org_countries' => Country::class,
            'org_ministries' => Ministry::class,
            'org_regions' => Region::class,
        ]);
        $settings = $this->app->make(SettingsScopeRegistrar::class);
        foreach (['country' => Country::class, 'region' => Region::class] as $level => $model) {
            $settings->registerScope(level: $level, authorize: function (?string $id, ?string $schoolId, bool $platform) use ($level, $model): bool {
                if (! $platform && $schoolId !== null) {
                    GovernmentAdmission::require('government.settings.school_reference');
                }
                if ($id === null || ! $model::query()->whereKey($id)->exists()) {
                    return false;
                }

                if ($platform || $schoolId === null) {
                    return $platform;
                }
                $school = $this->app->make(SchoolReader::class)->get(schoolId: $schoolId);

                return $level === 'country'
                    ? $school?->countryId === $id
                    : $school?->regionId === $id;
            });
        }
        $settings->registerParents(level: 'region', parents: function (string $id): array {
            $query = Region::query();
            if (DB::transactionLevel() > 0) {
                $query->sharedLock();
            }

            return ['country' => $query->findOrFail($id)->country_id];
        });

        $modulePath = dirname(__DIR__, 3);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        MinistryStaffRetentionHandler::register(registry: $registry);
        $registry->registerErasure(contour: 'gov_staff_verifications', handler: MinistryVerificationRetainHandler::class, models: [MinistryStaffVerification::class], retentionBasis: 'FSM-23 / INV-137: preserve the historical documentary basis of government access.');
        GovShowcaseLifecycleVerdict::register(registry: $registry);
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(PrescreenPort::class, fn (): PrescreenPort => new HttpPrescreenPort($this->ownerClient('moderation'),
            fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => $purpose])));
        $this->app->bind(CurrentPrescreen::class, fn () => $this->app->make(PrescreenPort::class));
        $this->app->bind(ReplaceAttachments::class, fn (): ReplaceAttachments => new HttpFilesReplaceAttachments($this->filesClient(), $this->filesContext()));
        $this->app->bind(ResolveDownload::class, fn (): ResolveDownload => new HttpFilesResolveDownload($this->filesClient(), $this->filesContext()));
        $this->app->bind(StoreGeneratedFile::class, fn (): StoreGeneratedFile => new HttpFilesStoreGeneratedFile($this->filesClient(),
            fn (string $schoolId, string $purpose, ?string $actor): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'files', 'id' => $schoolId, 'purpose' => $purpose], $actor)));
        $this->app->bind(AccountReader::class, fn (): AccountReader => $this->identityReader());
        $this->app->bind(PlatformAdministratorDirectory::class, fn (): PlatformAdministratorDirectory => $this->identityReader());
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(RetentionDays::class, SnapshotRetentionDays::class);
        $this->app->bind(LifecycleSchoolDirectory::class, fn (): LifecycleSchoolDirectory => $this->acknowledgedSchoolDirectory());
        $this->app->bind(MinistryAuthorization::class, LocalMinistryAuthorization::class);
        $this->app->bind(GovernmentSchoolFacts::class, fn (): GovernmentSchoolFacts => new DeliveredGovernmentSchoolFacts(
            $this->app->make(SchoolFactInputs::class),
            $this->app->make(LocalGovernmentSchoolFacts::class),
            fn (): int => $this->app->make(AggregateSuppressor::class)->effectiveThreshold()));
        $this->app->bind(SchoolFactInputs::class, fn () => new SchoolFactInputs(
            $this->app->make(TenantContext::class), new ContractCatalog($this->contractsDir())));
        $this->app->bind(SchoolFactsConsumer::class, fn () => new SchoolFactsConsumer(
            new InboxDeduplicator, $this->app->make(SchoolFactInputs::class), $this->app->make(TenantContext::class)));
        $this->app->bind(SchoolFactsBackfill::class, fn () => new SchoolFactsBackfill(
            $this->schoolClient(), $this->app->make(SchoolFactInputs::class),
            $this->app->make(TenantContext::class), new ContractCatalog($this->contractsDir())));
    }

    /** Dedicated ACK read credential; no inventory or deletion authority. */
    private function acknowledgedSchoolDirectory(): HttpAcknowledgedLifecycleSchoolDirectory
    {
        $capability = 'government.platform.lifecycle_school_directory.read';
        $url = config('government.lifecycle_school_directory.url');
        $parts = is_string($url) ? parse_url($url) : false;
        $credential = config('government.lifecycle_school_directory.credential');
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;
        if (config('government.lifecycle_school_directory.enabled') !== true
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) !== 0
            || ! is_string($secret) || preg_match('/\A[A-Za-z0-9._~+\/-]{32,}={0,2}\z/', $secret) !== 1
            || $secret === getenv('GOVERNMENT_PLATFORM_CREDENTIAL')
            || ($credential['caller'] ?? null) !== 'government' || ($credential['owner'] ?? null) !== 'platform'
            || ($credential['operations'] ?? null) !== ['platform.lifecycle_school_directory.read']) {
            throw new CapabilityUnavailable($capability, 'government', 'ack_directory_configuration_incomplete');
        }
        ServiceCatalog::requireCapability($capability, 'government');
        if ((ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['owner'] ?? null) !== 'government') {
            throw new CapabilityUnavailable($capability, 'government', 'ack_directory_approval_owner_mismatch');
        }

        return new HttpAcknowledgedLifecycleSchoolDirectory($this->app->makeWith(WireClient::class, [
            'catalog' => new ContractCatalog($this->contractsDir()),
            'endpoint' => new OwnerEndpoint('government', 'platform', $url, $secret, testing: $this->app->environment('local', 'testing')),
        ]), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose,
        ]));
    }

    private function filesClient(): WireClient
    {
        $secret = getenv('GOVERNMENT_FILES_CREDENTIAL');
        $url = getenv('GOVERNMENT_FILES_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('government.files', 'files', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('government', 'files', $url, $secret, $testing));
    }

    /** @return \Closure(string): CallContext */
    private function filesContext(): \Closure
    {
        return fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'government', 'owner' => 'files', 'id' => null, 'purpose' => $purpose]);
    }

    /** wire client of the school owner (GOVERNMENT_SCHOOL_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function schoolClient(): WireClient
    {
        return $this->ownerClient('school');
    }

    /** online Identity facts for vetting (GOVERNMENT_IDENTITY_URL/_CREDENTIAL); platform-scoped, ids only. */
    private function identityReader(): HttpIdentityAccountReader
    {
        return new HttpIdentityAccountReader($this->ownerClient('identity'),
            fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose]));
    }

    /** Wire client of an owner (GOVERNMENT_<OWNER>_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function ownerClient(string $owner): WireClient
    {
        $prefix = 'GOVERNMENT_'.strtoupper($owner);
        $secret = getenv($prefix.'_CREDENTIAL');
        $url = getenv($prefix.'_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('government.'.$owner, $owner, 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('government', $owner, $url, $secret, $testing));
    }

    /** government owner wire boundary (reference reads); credentials come from government.wire.credentials. */
    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/wire.php', 'government.wire');
        $this->app->bind(ReviewerPrincipalValidator::class,
            fn () => new ReviewerPrincipalValidator($this->ownerClient('identity')));
        $this->app->bind(ReviewerPrepareClient::class,
            fn () => new ReviewerPrepareClient($this->filesClient()));
        $this->app->bind(\Government\Application\Ports\Identity\ReviewerPrincipalValidator::class,
            fn () => $this->app->make(ReviewerPrincipalValidator::class));
        $this->app->bind(PreparedAttachments::class,
            fn () => $this->app->make(ReviewerPrepareClient::class));
        $this->app->bind(ReviewerAdmissionHandlers::class, function () {
            $entries = config('government.wire.credentials');

            return new ReviewerAdmissionHandlers(new ContractCatalog($this->contractsDir()),
                new CredentialStore('government', is_array($entries) ? $entries : [], $this->app->environment('production')),
                $this->app->make(ReviewerAdmission::class),
                $this->app->make(ReviewerPreparation::class));
        });
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = new ContractCatalog($this->contractsDir());
            $handlers = new HandlerRegistry($catalog, 'government');
            $handlers->bind('government.tenants.read', fn ($request) => $this->app->make(TenantDirectoryHandlers::class)->read($request));
            $handlers->bind('government.territories.read', fn (OperationRequest $r) => $this->app->make(ReferenceWireHandlers::class)->territory($r));
            $handlers->bind('government.jurisdictions.read', fn (OperationRequest $r) => $this->app->make(ReferenceWireHandlers::class)->jurisdiction($r));
            $handlers->bind('government.visibility.check', fn (OperationRequest $r) => $this->app->make(VisibilityWireHandlers::class)->check($r));
            $entries = config('government.wire.credentials');

            return new WireKernel($catalog, 'government', new CredentialStore('government', is_array($entries) ? $entries : [], $this->app->environment('production')),
                $handlers, new InMemoryIdempotencyRegistry);
        });
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 6).'/contracts';
    }
}
