<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Providers;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Settings\ScopeAncestryLeases;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Outbox\InboxDeduplicator;
use Edufy\Outbox\LocalAuditWriter;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Database\Tenancy\TenantSqlPolicyRegistry;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SchoolOrg\Application\AssistedProcess\SchoolAssistedProcessCoordinator;
use SchoolOrg\Application\FilesExport\ExportSchoolReportVersionToFiles;
use SchoolOrg\Application\Government\ApplyJurisdictionChanged;
use SchoolOrg\Application\Onboarding\EnsureSchool;
use SchoolOrg\Application\ParentProgress\ResolveParentProgressScope;
use SchoolOrg\Application\Ports\Files\SchoolCrmVaultPort;
use SchoolOrg\Application\Ports\Government\TerritoryReader;
use SchoolOrg\Application\Ports\Identity\AccountGrants;
use SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer;
use SchoolOrg\Application\Ports\Platform\LifecycleSchoolDirectory;
use SchoolOrg\Application\Ports\School\SchoolMembershipReader;
use SchoolOrg\Application\Ports\School\SchoolPermissionReader;
use SchoolOrg\Application\Processes\CrmDocumentBridge;
use SchoolOrg\Application\Reports\UnavailableAttendanceGroupMembershipReadAdmission;
use SchoolOrg\Application\Reports\UnavailableAttendanceObligationPolicy;
use SchoolOrg\Application\Reports\UnavailableAttendanceRosterReadAdmission;
use SchoolOrg\Application\Reports\UnavailableAttendanceSessionReadAdmission;
use SchoolOrg\Application\Reports\UnavailableAttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessPort;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceObligationPolicy;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\ClassGroupMembershipWriter;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Contracts\ClassTeachingEnumerator;
use SchoolOrg\Contracts\ClassTeachingReader;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervalsReader;
use SchoolOrg\Contracts\ClassTermTeachingReader;
use SchoolOrg\Contracts\FilesExport\SchoolReportFilesExportPort;
use SchoolOrg\Contracts\HomeroomClassReader;
use SchoolOrg\Contracts\HomeroomClassRevisionReader;
use SchoolOrg\Contracts\JournalSubjectReader;
use SchoolOrg\Contracts\LessonPackSubjectAuthorityPort;
use SchoolOrg\Contracts\LessonTeachingBindingReader;
use SchoolOrg\Contracts\ParentProgressVisibilityPort;
use SchoolOrg\Contracts\PublicCardAuthorityPort;
use SchoolOrg\Contracts\ReportAuthorityPort;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\ReportPolicyPort;
use SchoolOrg\Contracts\ScheduleRecalculator;
use SchoolOrg\Contracts\ScheduleSource;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;
use SchoolOrg\Contracts\SchoolClassReader;
use SchoolOrg\Contracts\SchoolData;
use SchoolOrg\Contracts\SchoolLifecycleContexts;
use SchoolOrg\Contracts\SchoolMinistryDenormWriter;
use SchoolOrg\Contracts\SchoolOnboarder;
use SchoolOrg\Contracts\SchoolOrgAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\SchoolPermissionReader as OwnerSchoolPermissionReader;
use SchoolOrg\Contracts\SchoolProcessAuthorityPort;
use SchoolOrg\Contracts\SchoolProcessNotificationPort;
use SchoolOrg\Contracts\SchoolProcessPolicyPort;
use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Contracts\SchoolReportingCaptureChangesReader;
use SchoolOrg\Contracts\SchoolWireHandlers;
use SchoolOrg\Contracts\VisibilityDispatcherPort;
use SchoolOrg\Domain\Events\SchoolCreationAudited;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Domain\Models\WireCommand;
use SchoolOrg\Infrastructure\Authorization\LocalSchoolMembershipReader;
use SchoolOrg\Infrastructure\Authorization\MembershipPermissionReader;
use SchoolOrg\Infrastructure\Authorization\MembershipRoleSource;
use SchoolOrg\Infrastructure\ClassGroupMembershipEloquentWriter;
use SchoolOrg\Infrastructure\ClassSubjectStudentEloquentReader;
use SchoolOrg\Infrastructure\ClassTeachingEloquentReader;
use SchoolOrg\Infrastructure\ClassTermContextEloquentReader;
use SchoolOrg\Infrastructure\ClassTermGroupMembershipIntervalsEloquentReader;
use SchoolOrg\Infrastructure\ClassTermTeachingEloquentReader;
use SchoolOrg\Infrastructure\Clients\Files\HttpSchoolCrmVaultClient;
use SchoolOrg\Infrastructure\Clients\Government\HttpTerritoryReader;
use SchoolOrg\Infrastructure\Clients\Identity\HttpSchoolCreationAuthorizer;
use SchoolOrg\Infrastructure\Clients\Identity\IdentityPrincipals;
use SchoolOrg\Infrastructure\Erasure\SchoolLifecycleDirectory;
use SchoolOrg\Infrastructure\Erasure\SchoolOrgRetainHandler;
use SchoolOrg\Infrastructure\Erasure\TenantLifecycleContexts;
use SchoolOrg\Infrastructure\HomeroomClassEloquentReader;
use SchoolOrg\Infrastructure\Identity\CanonicalAccountGrants;
use SchoolOrg\Infrastructure\LessonTeachingBindingEloquentReader;
use SchoolOrg\Infrastructure\Messaging\JurisdictionChangedConsumer;
use SchoolOrg\Infrastructure\Reporting\LocalReportingCapture;
use SchoolOrg\Infrastructure\Reporting\SchoolOrgAttendanceSourceFrontierEloquentReader;
use SchoolOrg\Infrastructure\Reporting\SchoolReportingCaptureChangesEloquentReader;
use SchoolOrg\Infrastructure\ScheduleSourceReader;
use SchoolOrg\Infrastructure\SchoolClassEloquentReader;
use SchoolOrg\Infrastructure\SchoolClassGroupEloquentReader;
use SchoolOrg\Infrastructure\SchoolMinistryDenormEloquentWriter;
use SchoolOrg\Infrastructure\Tenancy\SchoolOrgTenantSqlCarrierRule;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableLessonPackSubjectAuthority;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableParentProgressVisibility;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailablePublicCardAuthorityPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableReportAuthorityPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableReportPolicyPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolAssistedProcess;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolProcessAuthorityPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolProcessNotificationPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolProcessPolicyPort;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolReportFilesExport;
use SchoolOrg\Presentation\Console\ClassifySchoolBillingProfilesCommand;
use SchoolOrg\Presentation\Console\OnboardSchoolCommand;
use SchoolOrg\Presentation\Console\ReconcileOrphansCommand;
use SchoolOrg\Presentation\Internal\BillingProfileHandlers;
use SchoolOrg\Presentation\Internal\StructureHandlers;
use SchoolOrg\Presentation\Internal\TenantCensusHandlers;
use SchoolOrg\Presentation\Internal\TenantDirectoryHandlers;
use SchoolOrg\Presentation\Internal\VisibilityDispatcher;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class SchoolOrgServiceProviderRegistration extends ServiceProvider
{
    /** container key of the school HandlerRegistry; each school module adds its served operations to it. */
    public const string WIRE_HANDLERS = SchoolWireHandlers::BINDING;

    public function register(): void
    {
        $this->registerCrmEvent();
        $this->app->bind(SchoolCrmVaultPort::class, fn (): SchoolCrmVaultPort => new HttpSchoolCrmVaultClient(
            fn (): WireClient => $this->crmOwnerClient('files'),
            $this->app->make(TenantContext::class),
            fn (string $schoolId, string $actorId): ?string => $this->crmActorCredential('files', $schoolId, $actorId),
            $this->allowsCrm(...),
        ));
        $this->app->when(LocalAuditWriter::class)->needs('$eventsByAction')->give([
            'admin.school.create' => SchoolCreationAudited::class,
        ]);
        $this->app->bind(ReportingCapture::class, LocalReportingCapture::class);
        $this->app->bind(SchoolReportingCaptureChangesReader::class, SchoolReportingCaptureChangesEloquentReader::class);
        $this->app->bind(AttendanceSourceFrontierContract::class, UnavailableAttendanceSourceFrontierContract::class);
        $this->app->bind(AttendanceObligationPolicy::class, UnavailableAttendanceObligationPolicy::class);
        $this->app->bind(SchoolOrgAttendanceSourceFrontierReader::class, SchoolOrgAttendanceSourceFrontierEloquentReader::class);
        $this->app->bind(AttendanceGroupMembershipReadAdmission::class, UnavailableAttendanceGroupMembershipReadAdmission::class);
        $this->app->bind(ClassTermGroupMembershipIntervalsReader::class, ClassTermGroupMembershipIntervalsEloquentReader::class);
        $this->app->bind(AttendanceSessionReadAdmission::class, UnavailableAttendanceSessionReadAdmission::class);
        $this->app->bind(ClassTermTeachingReader::class, ClassTermTeachingEloquentReader::class);
        $this->registerUnavailableAdapters();
        $this->registerWire();
        foreach ([SchoolPermissionReader::class => MembershipPermissionReader::class, MembershipRoleSource::class => MembershipRoleSource::class] as $abstract => $concrete) {
            $this->app->scoped($abstract, function () use ($concrete) {
                ServiceCatalog::requireCapability('school.identity_account_validation');

                return $this->app->build($concrete);
            });
        }
        // Public owner contract resolves through the existing guarded abstract above, never the concrete.
        $this->app->alias(SchoolPermissionReader::class, OwnerSchoolPermissionReader::class);
        $this->app->bind(LifecycleSchoolDirectory::class, SchoolLifecycleDirectory::class);
        $this->app->bind(SchoolLifecycleContexts::class, TenantLifecycleContexts::class);
        $this->app->bind(abstract: JournalSubjectReader::class, concrete: \SchoolOrg\Infrastructure\JournalSubjectReader::class);
        $this->app->bind(abstract: ScheduleSource::class, concrete: ScheduleSourceReader::class);
        $this->app->bind(abstract: ClassSubjectStudentReader::class, concrete: ClassSubjectStudentEloquentReader::class);
        $this->app->bind(abstract: ClassGroupMembershipWriter::class, concrete: ClassGroupMembershipEloquentWriter::class);
        $this->app->bind(abstract: HomeroomClassReader::class, concrete: HomeroomClassEloquentReader::class);
        $this->app->bind(abstract: HomeroomClassRevisionReader::class, concrete: HomeroomClassEloquentReader::class);
        $this->app->bind(abstract: ClassTeachingReader::class, concrete: ClassTeachingEloquentReader::class);
        $this->app->bind(abstract: ClassTeachingEnumerator::class, concrete: ClassTeachingEloquentReader::class);
        $this->app->bind(SchoolReader::class, static fn (): SchoolReader => new class implements SchoolReader
        {
            public function get(string $schoolId): ?SchoolData
            {
                $school = School::query()->find($schoolId);

                return $school === null ? null : new SchoolData(
                    id: $school->id,
                    timezone: $school->timezone,
                    isActive: $school->is_active,
                    countryId: $school->country_id,
                    regionId: $school->region_id,
                    billingClassificationStatus: $school->billing_classification_status ?? 'pending_classification',
                    ownershipKind: $school->ownership_kind?->value,
                    billingMode: $school->billing_mode?->value,
                    billingProfileRevision: $school->billing_profile_revision ?? 1,
                    billingProfileClassifiedAt: $school->billing_profile_classified_at?->toISOString(),
                );
            }
        });
        $this->app->bind(abstract: SchoolOnboarder::class, concrete: EnsureSchool::class);
        $this->app->bind(abstract: SchoolMinistryDenormWriter::class, concrete: SchoolMinistryDenormEloquentWriter::class);
        // The integration transport authenticates Government and restores the school tenant before dispatch.
        $this->app->bind(JurisdictionChangedConsumer::class, fn () => new JurisdictionChangedConsumer(
            new InboxDeduplicator, $this->app->make(ApplyJurisdictionChanged::class), $this->app->make(TenantContext::class)));
        $this->app->bind(abstract: SchoolClassReader::class, concrete: SchoolClassEloquentReader::class);
        $this->app->bind(abstract: SchoolClassGroupReadPort::class, concrete: SchoolClassGroupEloquentReader::class);
        $this->app->bind(ClassTermContextReader::class, ClassTermContextEloquentReader::class);
        $this->app->bind(AttendanceRosterReadAdmission::class, UnavailableAttendanceRosterReadAdmission::class);
        $this->app->bindIf(LessonPackSubjectAuthorityPort::class, UnavailableLessonPackSubjectAuthority::class);
        $this->app->bind(LessonTeachingBindingReader::class, LessonTeachingBindingEloquentReader::class);
        $this->app->bindIf(ParentProgressVisibilityPort::class, UnavailableParentProgressVisibility::class);
        $this->app->bindIf(ReportAuthorityPort::class, UnavailableReportAuthorityPort::class);
        $this->app->bindIf(ReportPolicyPort::class, UnavailableReportPolicyPort::class);
        $this->app->bindIf(SchoolProcessAuthorityPort::class, UnavailableSchoolProcessAuthorityPort::class);
        $this->app->bindIf(SchoolProcessPolicyPort::class, UnavailableSchoolProcessPolicyPort::class);
        $this->app->bindIf(SchoolProcessNotificationPort::class, UnavailableSchoolProcessNotificationPort::class);
        $this->app->bindIf(PublicCardAuthorityPort::class, UnavailablePublicCardAuthorityPort::class);
        $this->app->bindIf(SchoolReportFilesExportPort::class, UnavailableSchoolReportFilesExport::class);
        $this->app->scoped(ExportSchoolReportVersionToFiles::class, ExportSchoolReportVersionToFiles::class);
        $this->app->bindIf(SchoolAssistedProcessPort::class, UnavailableSchoolAssistedProcess::class);
        $this->app->scoped(ResolveParentProgressScope::class, ResolveParentProgressScope::class);
        $this->app->scoped(SchoolAssistedProcessCoordinator::class, SchoolAssistedProcessCoordinator::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('edufy:outbox:sweep')->everyMinute()->withoutOverlapping();
            $schedule->call(static fn () => app(CrmDocumentBridge::class)->resumePending())
                ->name('school:resume-crm-document-bridge')->everyMinute()->withoutOverlapping();
        });
        if ($this->app->bound(TenantSqlPolicyRegistry::class)) {
            $this->app->make(TenantSqlPolicyRegistry::class)->register('org_calendar_days', 'school', 'school_id');
        }

        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlCarrierPolicies::class)->rule(new SchoolOrgTenantSqlCarrierRule);
        $this->app->make(ScopeAncestryLeases::class)->register(static::class, 'org_schools', 'school', ['country_id', 'region_id', 'network_id', 'type_id']);
        if ($this->app->runningInConsole()) {
            $this->commands([
                OnboardSchoolCommand::class,
                ReconcileOrphansCommand::class,
                ClassifySchoolBillingProfilesCommand::class,
            ]);
        }
        // daily report-only reconcile of K1 orphans (no CASCADE).
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('school:reconcile-orphans')->dailyAt('03:40')->withoutOverlapping();
        });

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'org_archive', handler: SchoolOrgRetainHandler::class, models: [ClassSubject::class, ClassGroupMember::class, SchoolEventParticipant::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        $this->app->make(SettingsScopeRegistrar::class)->registerParents(
            level: 'school',
            parents: function (string $id): array {
                $query = School::query();
                if (DB::transactionLevel() > 0) {
                    $query->sharedLock();
                }
                $school = $query->findOrFail($id);

                return array_filter(['country' => $school->country_id, 'region' => $school->region_id,
                    'network' => $school->network_id, 'school_type' => $school->type_id], fn ($id): bool => $id !== null);
            },
        );
        foreach (['network' => SchoolNetwork::class, 'school_type' => SchoolType::class] as $level => $model) {
            $this->app->make(SettingsScopeRegistrar::class)->registerScope(level: $level, authorize: function (?string $id, ?string $schoolId, bool $platform) use ($level, $model): bool {
                $column = $level === 'network' ? 'network_id' : 'type_id';

                return $id !== null && $model::query()->whereKey($id)->exists()
                    && ($platform || School::query()->whereKey($schoolId)->where($column, $id)->exists());
            });
        }
        $this->app->make(SettingsScopeRegistrar::class)->registerScope(
            level: 'class',
            authorize: fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || SchoolClass::query()->whereKey($id)->where(column: 'school_id', operator: '=', value: $schoolId)->exists(),
        );
        $this->app->make(SettingsScopeRegistrar::class)->registerScope(
            level: 'class_subject',
            authorize: fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || ClassSubject::query()->whereKey($id)->where(column: 'school_id', operator: '=', value: $schoolId)->exists(),
        );
        foreach (['saved', 'deleted'] as $verb) {
            Event::listen('eloquent.'.$verb.': '.CalendarDay::class, function (CalendarDay $day): void {
                $date = $day->date->toDateString();
                $this->app->make(ScheduleRecalculator::class)->recalculate(schoolId: $day->school_id, from: $date, to: $date);
                $originalDate = $day->getOriginal('date');
                if ($originalDate instanceof Carbon && $originalDate->toDateString() !== $date) {
                    $old = $originalDate->toDateString();
                    $this->app->make(ScheduleRecalculator::class)->recalculate(schoolId: $day->school_id, from: $old, to: $old);
                }
            });
        }
        $modulePath = dirname(__DIR__, 3);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }

    /** the school owner boundary (contracts/school/http/v1); one handler per served operation. */
    private function registerCrmEvent(): void
    {
        // The v1 event schema owns the payload. This supplies carrier routing metadata.
        $definition = [
            'name' => CrmDocumentBridge::EVENT, 'schema_version' => 1, 'owner_module' => 'Showcase',
            'class' => DomainEvent::class, 'payload_fields' => [], 'emitters' => [],
            'subscribers' => [CrmDocumentBridge::CONSUMER_KEY],
            'cancellable' => false, 'status' => 'active', 'deprecated_since' => null, 'replaced_by' => null,
            'scope' => 'school',
        ];
        $this->app->extend(EventRegistry::class, fn (EventRegistry $base): EventRegistry => new readonly class($base, $definition, $this->app) implements EventRegistry
        {
            public function __construct(private EventRegistry $base, private array $definition, private Container $container) {}

            public function all(): array
            {
                return [...$this->base->all(), $this->definition];
            }

            public function definition(string $name, int $version): array
            {
                return $name === CrmDocumentBridge::EVENT && $version === 1
                    ? $this->definition
                    : $this->base->definition($name, $version);
            }

            public function validate(DomainEvent $event): array
            {
                return $this->base->validate($event);
            }

            public function subscriber(string $consumerKey): callable
            {
                return $consumerKey === CrmDocumentBridge::CONSUMER_KEY
                    ? [$this->container->make(CrmDocumentBridge::class), 'handle']
                    : $this->base->subscriber($consumerKey);
            }
        });
    }

    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/wire.php', 'school.wire');
        $this->app->singleton(VisibilityDispatcher::class);
        $this->app->alias(VisibilityDispatcher::class, VisibilityDispatcherPort::class);
        $this->app->singleton(self::WIRE_HANDLERS, function (): HandlerRegistry {
            $handlers = new HandlerRegistry(new ContractCatalog($this->wireContractsDir()), 'school');
            // one operation, per-object-type resolvers contributed by the owning modules (Journal, Clubs).
            $handlers->bind('school.tenants.read', fn ($request) => $this->app->make(TenantDirectoryHandlers::class)->read($request));
            $handlers->bind('school.tenants.census', fn ($request) => $this->app->make(TenantCensusHandlers::class)->read($request));
            $handlers->bind('school.visibility.check', fn (OperationRequest $r): HandlerResult => $this->app->make(VisibilityDispatcher::class)->check($r));
            $handlers->bind('school.structure.read', fn ($request) => $this->app->make(StructureHandlers::class)->read($request));
            $handlers->bind('school.billing_profile.read', fn ($request) => $this->app->make(BillingProfileHandlers::class)->read($request));

            return $handlers;
        });
        $this->app->singleton(IdempotencyRegistry::class, fn () => new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: (new WireCommand)->getTable(), owner: 'school',
        ));
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $entries = config('school.wire.credentials');

            return new WireKernel(
                catalog: new ContractCatalog($this->wireContractsDir()),
                owner: 'school',
                credentials: new CredentialStore('school', is_array($entries) ? $entries : [], $this->app->environment('production')),
                handlers: $this->app->make(self::WIRE_HANDLERS),
                registry: $this->app->make(IdempotencyRegistry::class),
            );
        });
    }

    /** wire client of the government owner (SCHOOL_GOVERNMENT_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
    private function governmentClient(): WireClient
    {
        $secret = getenv('SCHOOL_GOVERNMENT_CREDENTIAL');
        $url = getenv('SCHOOL_GOVERNMENT_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.government', 'government', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('g', 32);
        }

        return new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('school', 'government', $url, $secret, $testing));
    }

    private function identityClient(): WireClient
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

        return new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('school', 'identity', $url, $secret, $testing));
    }

    private function allowsCrm(string $schoolId, string $actorId): bool
    {
        $credential = $this->crmActorCredential('commerce', $schoolId, $actorId);
        $reply = $this->crmOwnerClient('commerce')->call('commerce.entitlements.check_many', [
            'actor_ref' => $credential === null ? 'service:school' : 'user:'.$actorId,
            'beneficiary_ref' => 'school:'.$schoolId,
            'school_id' => $schoolId,
            'service_contexts' => ['school_lesson'],
            'feature_keys' => ['platform.school_crm'],
            'include_wallets' => false,
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'commerce', 'id' => $schoolId, 'purpose' => 'entitlements.check_many',
        ], actorCredential: $credential));
        if (! $reply->ok() || $reply->pending()) {
            throw new CapabilityUnavailable('commerce.entitlements.check_many', 'commerce',
                'wire:'.($reply->error->value ?? 'contract_violation').':'.$reply->outcome->value);
        }

        return ($reply->data['result']['features']['platform.school_crm']['outcome'] ?? null) === 'allow';
    }

    private function crmActorCredential(string $owner, string $schoolId, string $actorId): ?string
    {
        if ($this->app->bound('school.crm.actor_credential')) {
            return ($this->app->make('school.crm.actor_credential'))($owner, $schoolId, $actorId);
        }

        return $this->app->runningInConsole() || ! $this->app->bound('request')
            ? null
            : $this->app['request']->header('X-'.ucfirst($owner).'-Actor-Credential');
    }

    private function crmOwnerClient(string $owner): WireClient
    {
        $prefix = 'SCHOOL_'.strtoupper($owner);
        $url = getenv($prefix.'_URL');
        $credential = getenv($prefix.'_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($credential) || strlen($credential) < 32) {
            throw new CapabilityUnavailable('school.crm.workspace', $owner, 'wire:unconfigured');
        }

        return new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint(
            'school', $owner, $url, $credential, ! $this->app->environment('production'),
        ));
    }

    private function wireContractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 6).'/contracts';
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->scoped(IdentityPrincipals::class, fn (): IdentityPrincipals => new IdentityPrincipals($this->identityClient()));
        $this->app->bind(SchoolCreationAuthorizer::class, HttpSchoolCreationAuthorizer::class);
        $this->app->bind(TerritoryReader::class, fn (): TerritoryReader => new HttpTerritoryReader($this->governmentClient(),
            static fn (): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'government', 'id' => null, 'purpose' => 'school.territory.select'])));
        $this->app->bind(SchoolMembershipReader::class, LocalSchoolMembershipReader::class);
        $this->app->bind(AccountGrants::class, CanonicalAccountGrants::class);
    }
}
