<?php

declare(strict_types=1);

namespace AiCore;

use AiCore\Application\Compliance\CrossBorderInteractiveGate;
use AiCore\Application\Compliance\CrossBorderReport;
use AiCore\Application\Compliance\DispatchInteractiveTransfer;
use AiCore\Application\Compliance\InteractiveAdapterCatalog;
use AiCore\Application\Compliance\RecordRknNotification;
use AiCore\Application\Compliance\RegisterRecipientAssessment;
use AiCore\Application\Crisis\EscalateCrisisNotification;
use AiCore\Application\Crisis\ReportCrisisEvent;
use AiCore\Application\Crisis\ReviewCrisisEvent;
use AiCore\Application\Dictation\ConfirmDictation;
use AiCore\Application\Dictation\RouteDictationDraft;
use AiCore\Application\Dictation\StartDictation;
use AiCore\Application\Jobs\SweepIdleSessionsJob;
use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Lifecycle\ComplianceRetentionHandler;
use AiCore\Application\Lifecycle\InteractiveErasureHandler;
use AiCore\Application\Lifecycle\InteractiveRetentionHandler;
use AiCore\Application\Ports\Commerce\AgentDefaultStateReader;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Commerce\SlotReservationRepository;
use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Application\Ports\Identity\ConsentHistory;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Identity\PrivacyReviewAuthority;
use AiCore\Application\Ports\Identity\StudentAgeReader;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use AiCore\Application\Ports\Platform\PartitionRetentionPort;
use AiCore\Application\Ports\Platform\RetentionDays;
use AiCore\Application\Ports\Platform\RetentionHoldFacts;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Application\Ports\School\CrisisStakeholderReader;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Application\Profile\SerializePersonalArtifacts;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Application\Reconciliation\CreditSpendReport;
use AiCore\Application\Reconciliation\ReconcileCreditBijection;
use AiCore\Application\Registry\AgentRegistryImpl;
use AiCore\Application\Registry\ResolveEffectiveAutonomy;
use AiCore\Application\Run\CancelAgentRun;
use AiCore\Application\Run\CompleteAgentRun;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Application\Run\RecordRunIntent;
use AiCore\Application\Run\RejectAgentRun;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\ResolveSubjectScope;
use AiCore\Application\Run\RunIntentGate;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\AgentRunCancellation;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\AtRiskStudentsReader;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\CrisisDetectionParser;
use AiCore\Contracts\CrisisReporter;
use AiCore\Contracts\InteractiveTransferPort;
use AiCore\Contracts\KnowledgeProfile;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\MeteringPort;
use AiCore\Contracts\ParentDigestArtifactReader;
use AiCore\Contracts\PersonalArtifactLock;
use AiCore\Contracts\PersonalArtifactWriter;
use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Contracts\TaskConfirmation;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Domain\Compliance\RussianProductionCalendar;
use AiCore\Domain\Fsm\AiTaskMachine;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiPrimaryCollection;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Services\AiDisclosureService;
use AiCore\Domain\Sessions\StateMachines\AiSessionMachine;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use AiCore\Infrastructure\Agents\CrisisAgent;
use AiCore\Infrastructure\Agents\CrisisDetectionParserService;
use AiCore\Infrastructure\Billing\EloquentAgentDefaultStateReader;
use AiCore\Infrastructure\Billing\EloquentSlotReservationRepository;
use AiCore\Infrastructure\Clients\Commerce\HttpAgentEntitlements;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
use AiCore\Infrastructure\Clients\Commerce\HttpCommerceReservations;
use AiCore\Infrastructure\Clients\Identity\HttpConsentHistory;
use AiCore\Infrastructure\Clients\Identity\HttpConsentService;
use AiCore\Infrastructure\Clients\Identity\HttpPrivacyReviewAuthority;
use AiCore\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use AiCore\Infrastructure\Clients\Identity\IdentityConsents;
use AiCore\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use AiCore\Infrastructure\Clients\Platform\HttpLifecycleSchoolDirectory;
use AiCore\Infrastructure\Clients\School\HttpCrisisStakeholderReader;
use AiCore\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use AiCore\Infrastructure\Compliance\RecordingInteractiveTransfer;
use AiCore\Infrastructure\Crisis\CrisisAuditReader;
use AiCore\Infrastructure\Crisis\CrisisReporterImpl;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use AiCore\Infrastructure\Detectors\ActiveSlotEquivalenceDetector;
use AiCore\Infrastructure\Detectors\AtomicHomeworkMarkDetector;
use AiCore\Infrastructure\Detectors\AwaitingConfirmationSweepViolationDetector;
use AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector;
use AiCore\Infrastructure\Detectors\CrisisAwaitingConfirmationDetector;
use AiCore\Infrastructure\Detectors\CrisisEventWithoutNotificationDetector;
use AiCore\Infrastructure\Detectors\DuplicateActiveSubjectDetector;
use AiCore\Infrastructure\Detectors\PartialConsumeLedgerDetector;
use AiCore\Infrastructure\Detectors\PublishedWithoutEntitlementDetector;
use AiCore\Infrastructure\Detectors\UnconfirmedDomainAttestationDetector;
use AiCore\Infrastructure\Detectors\WithdrawnSubjectActiveRunDetector;
use AiCore\Infrastructure\Erasure\AiErasureHandler;
use AiCore\Infrastructure\Interactive\NoAvatarAdapterCatalog;
use AiCore\Infrastructure\Lifecycle\AiLessonSummaryRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\AiRecommendationRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\AiTaskPayloadRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\AiVlmSessionSubjectResolver;
use AiCore\Infrastructure\Lifecycle\AuthorizedPersonalArtifactWriter;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use AiCore\Infrastructure\Lifecycle\CrisisRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\KnowledgeMapRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use AiCore\Infrastructure\Lifecycle\PrimaryCollectionRetentionPolicy;
use AiCore\Infrastructure\Llm\FakeLlmDriver;
use AiCore\Infrastructure\Llm\LlmDriverManager;
use AiCore\Infrastructure\Metering\TaskFieldsMetering;
use AiCore\Infrastructure\Persistence\AgentTaskReaderImpl;
use AiCore\Infrastructure\Persistence\AiTaskWriteGuard;
use AiCore\Infrastructure\Persistence\KnowledgeMapStoreRepository;
use AiCore\Infrastructure\Registry\AgentDefinitions;
use AiCore\Infrastructure\Run\AgentRunCancellationImpl;
use AiCore\Infrastructure\Settings\PolicySnapshotSettings;
use AiCore\Infrastructure\Settings\SnapshotRetentionDays;
use AiCore\Infrastructure\Tenancy\AiCoreTenantSqlExemption;
use AiCore\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use AiCore\Infrastructure\Unavailable\CommerceEntitlementPort;
use AiCore\Infrastructure\Unavailable\CommerceReservationsUnavailable;
use AiCore\Infrastructure\Unavailable\ContentLibrarySegmentUnavailable;
use AiCore\Infrastructure\Unavailable\ContentSessionKnowledgeUnavailable;
use AiCore\Infrastructure\Unavailable\ContentTopicResolutionUnavailable;
use AiCore\Infrastructure\Unavailable\IdentityConsentHistory;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
use AiCore\Infrastructure\Unavailable\IdentityPrivacyReviewAuthority;
use AiCore\Infrastructure\Unavailable\IdentityStudentAgeReader;
use AiCore\Infrastructure\Unavailable\PlatformErasureReviewSource;
use AiCore\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory;
use AiCore\Infrastructure\Unavailable\PlatformPartitionRetentionPort;
use AiCore\Infrastructure\Unavailable\PlatformRetentionHoldFacts;
use AiCore\Infrastructure\Unavailable\SchoolCrisisStakeholderReader;
use AiCore\Infrastructure\Unavailable\SchoolSchoolMembershipReader;
use AiCore\Infrastructure\Voice\FakeVoiceSessionDriver;
use AiCore\Infrastructure\Voice\VoiceDriverManager;
use AiCore\Policies\CrisisEventPolicy;
use AiCore\Presentation\Console\ApplyConsentRevocationsCommand;
use AiCore\Presentation\Console\CreditSpendReportCommand;
use AiCore\Presentation\Console\CrossBorderReportCommand;
use AiCore\Presentation\Console\EnsureAiPartitionsCommand;
use AiCore\Presentation\Console\EvalTutorCommand;
use AiCore\Presentation\Console\ExecuteAiRunsCommand;
use AiCore\Presentation\Console\MaintainAiRunLeasesCommand;
use AiCore\Presentation\Console\ProcessSessionClosuresCommand;
use AiCore\Presentation\Console\ReconcileAiRunsCommand;
use AiCore\Presentation\Console\ReconcileCreditsCommand;
use AiCore\Presentation\Console\RunAiDetectorsCommand;
use AiCore\Presentation\Console\SweepAiSessionsCommand;
use AiCore\Presentation\Console\SweepAiTasksCommand;
use BackedEnum;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolvers;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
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
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class AiCoreServiceProvider extends ServiceProvider
{
    private const BILLING_OPERATIONS = [
        'commerce.credit_accounts.resolve', 'commerce.entitlements.check', 'commerce.ledger.read',
        'commerce.reservations.capture', 'commerce.reservations.release', 'commerce.reservations.renew',
        'commerce.reservations.reserve', 'commerce.reservations.status',
    ];

    public function register(): void
    {
        $this->app->bind(PersonalArtifactLock::class, SerializePersonalArtifacts::class);
        $this->app->scoped(PersonalArtifactWriter::class, AuthorizedPersonalArtifactWriter::class);
        $this->registerUnavailableAdapters();
        $modulePath = dirname(__DIR__);
        $this->mergeConfigFrom(path: $modulePath.'/config/aicore.php', key: 'aicore');
        $this->mergeConfigFrom($modulePath.'/config/billing.php', 'aicore.billing');
        $this->mergeConfigFrom($modulePath.'/config/lifecycle-school-directory.php', 'aicore.lifecycle_school_directory');
        $this->registerWire();

        $this->app->singleton(abstract: AgentRegistry::class, concrete: AgentRegistryImpl::class);
        $this->app->scoped(abstract: ResolveEffectiveAutonomy::class, concrete: ResolveEffectiveAutonomy::class);
        $this->app->scoped(abstract: LlmPort::class, concrete: LlmDriverManager::class);
        $this->app->singleton(abstract: FakeVoiceSessionDriver::class, concrete: FakeVoiceSessionDriver::class);
        $this->app->scoped(abstract: VoiceSessionPort::class, concrete: VoiceDriverManager::class);
        $this->app->scoped(abstract: AiDisclosureService::class, concrete: AiDisclosureService::class);
        $this->app->scoped(abstract: StartDictation::class, concrete: StartDictation::class);
        $this->app->scoped(abstract: RouteDictationDraft::class, concrete: RouteDictationDraft::class);
        $this->app->scoped(abstract: ConfirmDictation::class, concrete: ConfirmDictation::class);
        $this->app->scoped(abstract: MeteringPort::class, concrete: TaskFieldsMetering::class);
        $this->app->scoped(abstract: AgentRunner::class, concrete: StartAgentRun::class);
        $this->app->scoped(abstract: AgentTaskReader::class, concrete: AgentTaskReaderImpl::class);
        $this->app->scoped(abstract: SlotReservationRepository::class, concrete: EloquentSlotReservationRepository::class);
        $this->app->scoped(abstract: AgentDefaultStateReader::class, concrete: EloquentAgentDefaultStateReader::class);
        $this->app->bind(abstract: AtRiskStudentsReader::class, concrete: Infrastructure\Persistence\AtRiskStudentsReaderImpl::class);
        $this->app->bind(abstract: ParentDigestArtifactReader::class, concrete: Infrastructure\Persistence\ParentDigestArtifactReaderImpl::class);
        $this->app->scoped(abstract: AgentRunCancellation::class, concrete: AgentRunCancellationImpl::class);
        $this->app->scoped(abstract: TaskConfirmation::class, concrete: ConfirmAgentRun::class);
        $this->app->scoped(abstract: ResolveSubjectScope::class, concrete: ResolveSubjectScope::class);
        $this->app->scoped(abstract: CompleteAgentRun::class, concrete: CompleteAgentRun::class);
        $this->app->scoped(abstract: CancelAgentRun::class, concrete: CancelAgentRun::class);
        $this->app->scoped(abstract: RejectAgentRun::class, concrete: RejectAgentRun::class);
        $this->app->scoped(abstract: SweepStaleRunsJob::class, concrete: SweepStaleRunsJob::class);
        $this->app->scoped(abstract: SweepIdleSessionsJob::class, concrete: SweepIdleSessionsJob::class);
        $this->app->singleton(abstract: FakeLlmDriver::class, concrete: FakeLlmDriver::class);
        $this->app->scoped(abstract: AiTaskWriteGuard::class, concrete: AiTaskWriteGuard::class);
        $this->app->scoped(abstract: CrisisReporter::class, concrete: CrisisReporterImpl::class);
        $this->app->scoped(abstract: ReportCrisisEvent::class, concrete: ReportCrisisEvent::class);
        $this->app->scoped(abstract: ReviewCrisisEvent::class, concrete: ReviewCrisisEvent::class);
        $this->app->scoped(abstract: EscalateCrisisNotification::class, concrete: EscalateCrisisNotification::class);
        $this->app->scoped(abstract: CrisisAuditReader::class, concrete: CrisisAuditReader::class);
        $this->app->scoped(abstract: CrisisSlaMetrics::class, concrete: CrisisSlaMetrics::class);
        $this->app->scoped(abstract: CrisisEventPolicy::class, concrete: CrisisEventPolicy::class);
        $this->app->scoped(abstract: CrisisDetectionParser::class, concrete: CrisisDetectionParserService::class);
        $this->app->scoped(abstract: CrisisAgent::class, concrete: CrisisAgent::class);
        $this->app->scoped(abstract: KnowledgeProfile::class, concrete: UpdateKnowledgeMap::class);
        $this->app->scoped(abstract: UpdateKnowledgeMap::class, concrete: UpdateKnowledgeMap::class);
        $this->app->scoped(abstract: ReadKnowledgeAggregate::class, concrete: ReadKnowledgeAggregate::class);
        $this->app->scoped(abstract: ConsentRevocationHandler::class, concrete: ConsentRevocationHandler::class);
        $this->app->scoped(Contracts\ProfileWriteAdmission::class, ConsentRevocationHandler::class);
        $this->app->scoped(abstract: KnowledgeMapStoreRepository::class, concrete: KnowledgeMapStoreRepository::class);
        $this->app->singleton(abstract: AtomicHomeworkMarkDetector::class, concrete: AtomicHomeworkMarkDetector::class);
        $this->app->singleton(abstract: CrisisAwaitingConfirmationDetector::class, concrete: CrisisAwaitingConfirmationDetector::class);
        $this->app->singleton(abstract: CrisisEventWithoutNotificationDetector::class, concrete: CrisisEventWithoutNotificationDetector::class);
        $this->app->singleton(abstract: DuplicateActiveSubjectDetector::class, concrete: DuplicateActiveSubjectDetector::class);
        $this->app->singleton(abstract: ActiveSlotEquivalenceDetector::class, concrete: ActiveSlotEquivalenceDetector::class);
        $this->app->singleton(abstract: UnconfirmedDomainAttestationDetector::class, concrete: UnconfirmedDomainAttestationDetector::class);
        $this->app->singleton(abstract: AwaitingConfirmationSweepViolationDetector::class, concrete: AwaitingConfirmationSweepViolationDetector::class);
        $this->app->singleton(abstract: WithdrawnSubjectActiveRunDetector::class, concrete: WithdrawnSubjectActiveRunDetector::class);
        $this->app->singleton(abstract: PublishedWithoutEntitlementDetector::class, concrete: PublishedWithoutEntitlementDetector::class);
        $this->app->singleton(abstract: CreditAccountXorViolationDetector::class, concrete: CreditAccountXorViolationDetector::class);
        $this->app->singleton(abstract: PartialConsumeLedgerDetector::class, concrete: PartialConsumeLedgerDetector::class);
        $this->app->scoped(abstract: ReconcileCreditBijection::class, concrete: ReconcileCreditBijection::class);
        $this->app->scoped(abstract: CreditSpendReport::class, concrete: CreditSpendReport::class);
        $this->app->scoped(abstract: AvatarAdapterCatalog::class, concrete: NoAvatarAdapterCatalog::class);
        $this->app->scoped(abstract: RussianProductionCalendar::class, concrete: RussianProductionCalendar::class);
        $this->app->scoped(abstract: InteractiveAdapterCatalog::class, concrete: InteractiveAdapterCatalog::class);
        $this->app->scoped(abstract: RegisterRecipientAssessment::class, concrete: RegisterRecipientAssessment::class);
        $this->app->scoped(abstract: RecordRknNotification::class, concrete: RecordRknNotification::class);
        $this->app->scoped(abstract: CrossBorderInteractiveGate::class, concrete: CrossBorderInteractiveGate::class);
        $this->app->scoped(abstract: CrossBorderReport::class, concrete: CrossBorderReport::class);
        $this->app->scoped(abstract: DispatchInteractiveTransfer::class, concrete: DispatchInteractiveTransfer::class);
        $this->app->singleton(abstract: InteractiveTransferPort::class, concrete: RecordingInteractiveTransfer::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new AiCoreTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(self::class, 'ai_tasks', 'ai_lesson_summaries', 'ai_recommendations', 'ai_sessions');

        $this->app->make(AgentDefinitions::class)->registerAll();
        $this->app->make(PersonalDataSubjectResolvers::class)->register(new AiVlmSessionSubjectResolver);

        $machines = $this->app->make(StateMachineRegistrar::class);
        $taskMachine = $this->app->make(AiTaskMachine::class);
        $machines->register(
            subjectType: 'ai_task',
            modelClass: AiTask::class,
            edges: $taskMachine->transitions(),
        );
        $machines->registerCreation(
            subjectType: 'ai_task',
            edge: 'task.create',
            transitionFactory: fn () => $taskMachine->creation(),
        );
        $sessionMachine = $this->app->make(AiSessionMachine::class);
        $machines->register(
            subjectType: 'ai_session',
            modelClass: AiSession::class,
            edges: $sessionMachine->transitions(),
        );
        $machines->registerCreation(
            subjectType: 'ai_session',
            edge: 'session.start',
            transitionFactory: fn () => $sessionMachine->creation(),
        );
        $machines->register(
            subjectType: 'ai_session_media',
            modelClass: AiSession::class,
            edges: $this->app->make(MediaModeMachine::class)->transitions(),
            carrier: new NamedStateCarrier(
                fields: ['realtime_media_mode'],
                read: static function (array $snapshot): string {
                    $mode = $snapshot['realtime_media_mode'] ?? '';
                    if ($mode instanceof BackedEnum) {
                        return is_string($mode->value) ? $mode->value : '';
                    }

                    return is_string($mode) ? $mode : '';
                },
                changes: static fn (string $target): array => ['realtime_media_mode' => $target],
            ),
        );

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $event->connection->beforeExecuting(
                fn (string $sql) => $this->app->make(AiTaskWriteGuard::class)->check(sql: $sql),
            );
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                EnsureAiPartitionsCommand::class,
                RunAiDetectorsCommand::class,
                SweepAiTasksCommand::class,
                ExecuteAiRunsCommand::class,
                MaintainAiRunLeasesCommand::class,
                ProcessSessionClosuresCommand::class,
                ApplyConsentRevocationsCommand::class,
                ReconcileAiRunsCommand::class,
                SweepAiSessionsCommand::class,
                EvalTutorCommand::class,
                ReconcileCreditsCommand::class,
                CreditSpendReportCommand::class,
                CrossBorderReportCommand::class,
            ]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('ai:ensure-partitions')->daily();
            $schedule->command('ai:tasks:sweep')->everyMinute()->withoutOverlapping();
            $schedule->command('ai:runs:leases')->everyMinute()->withoutOverlapping()->runInBackground();
            $schedule->command('ai:sessions:sweep')->everyMinute()->withoutOverlapping();
            $schedule->command('ai:consents:apply')->everyMinute()->withoutOverlapping();
        });

        $modulePath = dirname(__DIR__);

        $this->loadRoutesFrom($modulePath.'/routes/internal.php');

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        $registry->register(model: KnowledgeMapEntry::class, policy: KnowledgeMapRetentionPolicy::class);
        $registry->register(model: AiRecommendation::class, policy: AiRecommendationRetentionPolicy::class);
        $registry->register(model: AiLessonSummary::class, policy: AiLessonSummaryRetentionPolicy::class);
        $registry->register(model: AiTaskPayload::class, policy: AiTaskPayloadRetentionPolicy::class);
        $registry->register(model: AiCrisisEvent::class, policy: CrisisRetentionPolicy::class);
        $registry->register(model: AiPrimaryCollection::class, policy: PrimaryCollectionRetentionPolicy::class);
        InteractiveRetentionHandler::register(registry: $registry);
        InteractiveErasureHandler::register(registry: $registry);
        ComplianceRetentionHandler::register(registry: $registry);
        $registry->registerErasure(
            contour: 'ai_personal',
            handler: AiErasureHandler::class,
            models: [
                KnowledgeMapEntry::class,
                AiRecommendation::class,
                AiLessonSummary::class,
                AiTaskPayload::class,
                AiCrisisEvent::class,
                AiPrimaryCollection::class,
            ],
        );
    }

    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/wire.php', 'aicore.wire');
        $this->app->bind(ActorPrincipal::class, fn (Application $app) => new Infrastructure\Clients\Identity\HttpActorPrincipal($this->identityClient($app)));
        $this->app->singleton(ContractCatalog::class, fn () => new ContractCatalog($this->wireContractsDir()));
        $this->app->singleton(CredentialStore::class, fn () => new CredentialStore(
            'ai', config('aicore.wire.credentials', []), $this->app->environment('production'),
        ));
        $this->app->singleton(IdempotencyRegistry::class, fn () => new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: (new Domain\Models\WireCommand)->getTable(), owner: 'ai',
        ));
        $this->app->singleton(WireKernel::class, function () {
            $catalog = $this->app->make(ContractCatalog::class);
            $handlers = new HandlerRegistry($catalog, 'ai');
            $runs = $this->app->make(Presentation\Internal\RunsHandlers::class);
            $requests = $this->app->make(Presentation\Internal\RunRequestsHandlers::class);
            $handlers->bind('ai.runs.request',
                fn ($request) => $requests->request($request),
                fn ($request) => $requests->authorize($request),
                prepare: fn ($request, $hash, $binding) => $requests->prepare($request, $hash, $binding),
                revalidate: fn ($request) => $requests->revalidate($request),
            );
            $handlers->bind('ai.runs.read', fn ($request) => $runs->read($request));
            $handlers->bind('ai.agents.read', fn ($request) => $this->app->make(Presentation\Internal\AgentsHandlers::class)->read($request));
            $handlers->bind('ai.runs.decide',
                fn ($request) => DB::transaction(fn () => $runs->decide($request)),
                fn ($request) => $runs->authorizeDecide($request),
                revalidate: fn ($request) => $runs->revalidateDecide($request),
            );

            return new WireKernel($catalog, 'ai', $this->app->make(CredentialStore::class),
                $handlers, $this->app->make(IdempotencyRegistry::class));
        });
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(ConsentService::class, function (Application $app): ConsentService {
            $client = $this->identityClient($app);
            if ($client === null) {
                return new IdentityConsentService;
            }

            return new HttpConsentService(new IdentityConsents($client));
        });
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(SchoolMembershipReader::class, function (Application $app): SchoolMembershipReader {
            $client = $this->schoolClient($app);

            return $client === null ? new SchoolSchoolMembershipReader : new HttpSchoolMembershipReader($client, $app->make(TenantContext::class));
        });
        $this->app->bind(StudentAgeReader::class, function (Application $app): StudentAgeReader {
            $client = $this->identityClient($app);

            return $client === null ? new IdentityStudentAgeReader : new HttpStudentAgeReader($client);
        });
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bind(ConsentHistory::class, function (Application $app): ConsentHistory {
            $client = $this->identityClient($app);

            return $client === null ? new IdentityConsentHistory : new HttpConsentHistory(new IdentityConsents($client));
        });
        $this->app->bind(PrivacyReviewAuthority::class, function (Application $app): PrivacyReviewAuthority {
            $client = $this->identityClient($app);

            return $client === null ? new IdentityPrivacyReviewAuthority : new HttpPrivacyReviewAuthority($client, $app->make(TenantContext::class));
        });
        $this->app->bind(ErasureReviewSource::class, PlatformErasureReviewSource::class);
        $this->app->bind(RetentionHoldFacts::class, PlatformRetentionHoldFacts::class);
        $this->app->bind(CreditLedgerQuery::class, function (Application $app): CreditLedgerQuery {
            if (config('aicore.billing.enabled', false) !== false) {
                return $this->billingClient($app);
            }
            [$url, $secret] = $this->commerceWire();
            if ($url === null || $secret === null) {
                return new CommerceCreditLedgerQuery;
            }

            return new Infrastructure\Clients\Commerce\HttpCreditActivity(
                new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('ai', 'commerce', $url, $secret, ! $app->environment('production'))),
                $app->make(TenantContext::class),
            );
        });
        $this->app->bind(LifecycleSchoolDirectory::class, function (Application $app): LifecycleSchoolDirectory {
            if (config('aicore.lifecycle_school_directory.enabled', false) !== false) {
                return $this->acknowledgedSchoolDirectory($app);
            }
            $url = getenv('AI_PLATFORM_URL');
            $secret = getenv('AI_PLATFORM_CREDENTIAL');
            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return new PlatformLifecycleSchoolDirectory;
            }

            return new HttpLifecycleSchoolDirectory(new WireClient(new ContractCatalog($this->wireContractsDir()),
                new OwnerEndpoint('ai', 'platform', $url, $secret, ! $app->environment('production'))));
        });
        $this->app->bind(EntitlementPort::class, function (Application $app): EntitlementPort {
            if (config('aicore.billing.enabled', false) !== false) {
                return $this->billingClient($app);
            }
            [$url, $secret] = $this->commerceWire();
            if ($url === null || $secret === null) {
                return new CommerceEntitlementPort;
            }

            return new HttpAgentEntitlements(new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('ai', 'commerce', $url, $secret, ! $app->environment('production'))), $app->make(TenantContext::class));
        });
        $this->app->bind(PartitionRetentionPort::class, PlatformPartitionRetentionPort::class);
        $this->app->bind(RetentionDays::class, SnapshotRetentionDays::class);
        $this->app->bind(CrisisStakeholderReader::class, function (Application $app): CrisisStakeholderReader {
            $client = $this->schoolClient($app);

            return $client === null ? new SchoolCrisisStakeholderReader : new HttpCrisisStakeholderReader($client, $app->make(TenantContext::class));
        });
        // commerce.reservations.* over the wire when AI_COMMERCE_URL/_CREDENTIAL are set; otherwise the named
        // Unavailable adapter (fails closed before any IO).
        $this->app->bind(CommerceReservations::class, function (Application $app): CommerceReservations {
            if (config('aicore.billing.enabled', false) !== false) {
                return $this->billingClient($app);
            }
            [$url, $secret] = $this->commerceWire();
            if ($url === null || $secret === null) {
                return new CommerceReservationsUnavailable;
            }

            return new HttpCommerceReservations(new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('ai', 'commerce', $url, $secret, ! $app->environment('production'))));
        });
        // Paid runs always use intents; an unconfigured Commerce client refuses admission.
        $this->app->bind(RunIntentGate::class, fn (Application $app): RunIntentGate => new RunIntentGate(
            $app->make(RecordRunIntent::class), $app->make(ReserveRunIntent::class)));
        // Content-owned reads use named unavailable adapters when no owning Content binding is configured.
        $this->app->bindIf(TopicResolutionPort::class, ContentTopicResolutionUnavailable::class);
        $this->app->bindIf(SessionKnowledgePort::class, ContentSessionKnowledgeUnavailable::class);
        $this->app->bindIf(LibrarySegmentPort::class, ContentLibrarySegmentUnavailable::class);
    }

    /** Local protocol integration only; owner grants and production activation require separate authority. */
    private function acknowledgedSchoolDirectory(Application $app): HttpAcknowledgedLifecycleSchoolDirectory
    {
        $capability = 'ai.platform.lifecycle_school_directory.read';
        if (! $app->environment('local', 'testing')) {
            throw new CapabilityUnavailable($capability, 'ai', 'p46_acceptance_required');
        }
        $url = config('aicore.lifecycle_school_directory.url');
        $parts = is_string($url) ? parse_url($url) : false;
        $credential = config('aicore.lifecycle_school_directory.credential');
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;
        if (config('aicore.lifecycle_school_directory.enabled') !== true
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) !== 0
            || ! is_string($secret) || preg_match('/\A[A-Za-z0-9._~+\/-]{32,}={0,2}\z/', $secret) !== 1
            || $secret === getenv('AI_PLATFORM_CREDENTIAL')
            || ($credential['caller'] ?? null) !== 'ai' || ($credential['owner'] ?? null) !== 'platform'
            || ($credential['operations'] ?? null) !== ['platform.lifecycle_school_directory.read']) {
            throw new CapabilityUnavailable($capability, 'ai', 'ack_directory_configuration_incomplete');
        }
        ServiceCatalog::requireCapability($capability, 'ai');
        if ((ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['owner'] ?? null) !== 'ai') {
            throw new CapabilityUnavailable($capability, 'ai', 'ack_directory_approval_owner_mismatch');
        }

        return new HttpAcknowledgedLifecycleSchoolDirectory($app->makeWith(WireClient::class, [
            'catalog' => new ContractCatalog($this->wireContractsDir()),
            'endpoint' => new OwnerEndpoint('ai', 'platform', $url, $secret, testing: true),
        ]), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose,
        ]));
    }

    /** Executable preparation only; neither a flag nor catalog availability authorizes production before ACCEPT. */
    private function billingClient(Application $app): HttpBillingClient
    {
        if (! $app->environment('local', 'testing')) {
            throw new CapabilityUnavailable('ai.billing.consumer', 'ai', 'p410_acceptance_required');
        }
        ServiceCatalog::requireCapability('ai.billing.consumer', 'ai');
        if ((ServiceCatalog::read('capabilities.json')['capabilities']['ai.billing.consumer']['owner'] ?? null) !== 'ai') {
            throw new CapabilityUnavailable('ai.billing.consumer', 'ai', 'billing_approval_owner_mismatch');
        }
        $url = config('aicore.billing.url');
        $credential = config('aicore.billing.credential', []);
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;
        $operations = is_array($credential) ? ($credential['operations'] ?? null) : null;
        if (is_array($operations)) {
            sort($operations);
        }
        if (config('aicore.billing.enabled') !== true || ! is_string($url)
            || filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || ! is_string($secret) || strlen(trim($secret)) < 32
            || ($credential['caller'] ?? null) !== 'ai' || ($credential['owner'] ?? null) !== 'commerce'
            || $operations !== self::BILLING_OPERATIONS) {
            throw new CapabilityUnavailable('ai.billing.consumer', 'ai', 'billing_configuration_incomplete');
        }

        return new HttpBillingClient($app->makeWith(WireClient::class, [
            'catalog' => new ContractCatalog($this->wireContractsDir()),
            'endpoint' => new OwnerEndpoint('ai', 'commerce', $url, $secret, testing: true),
        ]), $app->make(TenantContext::class));
    }

    /** @return array{0: ?string, 1: ?string} commerce wire URL and credential, or [null, null] when not configured */
    private function commerceWire(): array
    {
        $url = getenv('AI_COMMERCE_URL');
        $secret = getenv('AI_COMMERCE_CREDENTIAL');

        return is_string($url) && $url !== '' && is_string($secret) && strlen($secret) >= 32 ? [$url, $secret] : [null, null];
    }

    private function schoolClient(Application $app): ?WireClient
    {
        $url = getenv('AI_SCHOOL_URL');
        $secret = getenv('AI_SCHOOL_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }

        return new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('ai', 'school', $url, $secret, ! $app->environment('production')));
    }

    private function identityClient(Application $app): ?WireClient
    {
        $url = getenv('AI_IDENTITY_URL');
        $secret = getenv('AI_IDENTITY_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }

        return new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('ai', 'identity', $url, $secret, ! $app->environment('production')));
    }

    /** Contracts directory of the deployed image (EDUFY_WIRE_CONTRACTS) or of the workspace checkout. */
    private function wireContractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 4).'/contracts';
    }
}
