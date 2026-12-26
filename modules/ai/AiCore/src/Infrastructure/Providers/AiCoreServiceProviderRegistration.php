<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Providers;

use AgenTools\Ports\VoicePluginPort;
use AgenTools\Schema\CanonicalizationException;
use AgenTools\Schema\Canonicalizer;
use AgenTools\Schema\HashProfileVerifier;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\CanonicalJson;
use AgenToolsPlatform\Core\Context\ContextAccess;
use AgenToolsPlatform\Core\Context\DeploymentAccess;
use AgenToolsPlatform\Core\Context\ReadContextCompiler;
use AiCore\Application as AiCoreApplication;
use AiCore\Application\ChatTranscript\ArtifactVisibility;
use AiCore\Application\ChatTranscript\TranscriptAuthority;
use AiCore\Application\Compliance\CrossBorderInteractiveGate;
use AiCore\Application\Compliance\CrossBorderReport;
use AiCore\Application\Compliance\DispatchInteractiveTransfer;
use AiCore\Application\Compliance\InteractiveAdapterCatalog;
use AiCore\Application\Compliance\RecordRknNotification;
use AiCore\Application\Compliance\RegisterRecipientAssessment;
use AiCore\Application\Crisis\ApplyCrisisInboxReceipt;
use AiCore\Application\Crisis\EscalateBreachedCrisisWatchdog;
use AiCore\Application\Crisis\EscalateCrisisNotification;
use AiCore\Application\Crisis\ReportCrisisEvent;
use AiCore\Application\Crisis\ReviewCrisisEvent;
use AiCore\Application\Dictation\ConfirmDictation;
use AiCore\Application\Dictation\RouteDictationDraft;
use AiCore\Application\Dictation\StartDictation;
use AiCore\Application\Jobs\SweepIdleSessionsJob;
use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Lessons\SessionLearningContext;
use AiCore\Application\Lifecycle\ComplianceRetentionHandler;
use AiCore\Application\Lifecycle\InteractiveErasureHandler;
use AiCore\Application\Lifecycle\InteractiveRetentionHandler;
use AiCore\Application\Maintenance\PartitionMaintenance;
use AiCore\Application\Policies\CrisisEventPolicy;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\ControLLM\MeteredQuotaDebitPort;
use AiCore\Application\Ports\ControLLM\QuotaDebitPort;
use AiCore\Application\Ports\ControLLM\RateCardSnapshotPort;
use AiCore\Application\Ports\ControLLM\ReceiptAttestorPort;
use AiCore\Application\Ports\ControLLM\ReceiptStorePort;
use AiCore\Application\Ports\ControLLM\ReservationCoordinatorPort;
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
use AiCore\Application\Ports\Voice\VoiceSessionReconciler;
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
use AiCore\Application\Run\MaintainRunLeases;
use AiCore\Application\Run\RecordRunIntent;
use AiCore\Application\Run\RejectAgentRun;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\ResolveSubjectScope;
use AiCore\Application\Run\RunIntentGate;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Application\Usage\ReadSchoolAiUsage;
use AiCore\Contracts\Actions\ConfirmedActionEffectPort;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\AgentRunCancellation;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\AssistedProcess\AssistedProcessProposalPort;
use AiCore\Contracts\AtRiskStudentsReader;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\ChatTranscript\AssistantTranscriptBridgePort;
use AiCore\Contracts\ChatTranscript\AsyncSourceCustodyPort;
use AiCore\Contracts\Corpus\CorpusRetrievalInvalidationPort;
use AiCore\Contracts\CrisisDetectionParser;
use AiCore\Contracts\CrisisReporter;
use AiCore\Contracts\InteractiveTransferPort;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use AiCore\Contracts\Journey\TextPilotAdmissionPort;
use AiCore\Contracts\KnowledgeProfile;
use AiCore\Contracts\Lessons\CompleteSolutionPolicyPort;
use AiCore\Contracts\Lessons\LessonAssignmentSourcePort;
use AiCore\Contracts\Lessons\LessonPackProducerPort;
use AiCore\Contracts\Lessons\LessonProcessingAdmissionPort;
use AiCore\Contracts\Lessons\LessonSubjectAudiencePort;
use AiCore\Contracts\Lessons\LessonTimetableSlotPort;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Contracts\Lifecycle\ConsentCascadeAuthorityPort;
use AiCore\Contracts\Lifecycle\ContentTopicTombstonePort;
use AiCore\Contracts\Lifecycle\LearningExpiryProducerPort;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\MeteringPort;
use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Contracts\Observations\HumanHandoffRepositoryPort;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Contracts\ParentDigestArtifactReader;
use AiCore\Contracts\ParentProgress\GuardianProgressAuthorityPort;
use AiCore\Contracts\PersonalArtifactLock;
use AiCore\Contracts\PersonalArtifactWriter;
use AiCore\Contracts\Profiles\PedagogicalEvaluationGatePort;
use AiCore\Contracts\Profiles\PedagogicalReleaseAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalRuntimePinPort;
use AiCore\Contracts\ProfileWriteAdmission;
use AiCore\Contracts\Routing\MultiDeploymentRoutingPort;
use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Contracts\TaskConfirmation;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Contracts\Usage\AgentRuntimeUsageFeedPort;
use AiCore\Contracts\Usage\ProviderMonetaryCostPort;
use AiCore\Contracts\Usage\SchoolAiUsageReadAuthorityPort;
use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Domain\Compliance\RussianProductionCalendar;
use AiCore\Domain\Crisis\RuleBasedCrisisFloorDetector;
use AiCore\Domain\Events\CrisisDetected;
use AiCore\Domain\Events\NotificationsCrisisInboxDelivered;
use AiCore\Domain\Fsm\AiTaskMachine;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiPrimaryCollection;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Models\WireCommand;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Services\AiDisclosureService;
use AiCore\Domain\Sessions\StateMachines\AiSessionMachine;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use AiCore\Infrastructure\AgenTools\AgenToolsManagedRuntimeAdapter;
use AiCore\Infrastructure\AgenTools\SdkCanonicalJson;
use AiCore\Infrastructure\Agents\CrisisAgent;
use AiCore\Infrastructure\Agents\CrisisDetectionParserService;
use AiCore\Infrastructure\ChatTranscript\ContentSourceCustodyClient;
use AiCore\Infrastructure\ChatTranscript\MessengerHttpTranscriptBridge;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
use AiCore\Infrastructure\Clients\Content\HttpMaterialPassageReader;
use AiCore\Infrastructure\Clients\Identity\HttpActorPrincipal;
use AiCore\Infrastructure\Clients\Identity\HttpConsentHistory;
use AiCore\Infrastructure\Clients\Identity\HttpConsentService;
use AiCore\Infrastructure\Clients\Identity\HttpPrivacyReviewAuthority;
use AiCore\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use AiCore\Infrastructure\Clients\Identity\IdentityConsents;
use AiCore\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use AiCore\Infrastructure\Clients\Platform\HttpErasureReviewSource;
use AiCore\Infrastructure\Clients\School\HttpCrisisStakeholderReader;
use AiCore\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use AiCore\Infrastructure\Compliance\RecordingInteractiveTransfer;
use AiCore\Infrastructure\Context\HmacPromptPrefixCache;
use AiCore\Infrastructure\ControLLM\CommerceWireQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\ControLlmMonetaryCostReader;
use AiCore\Infrastructure\ControLLM\ControLlmMultiDeploymentRouter;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\ProviderReceiptAttestor;
use AiCore\Infrastructure\ControLLM\RateCardAdminService;
use AiCore\Infrastructure\ControLLM\RateCardManager;
use AiCore\Infrastructure\ControLLM\ReceiptStore;
use AiCore\Infrastructure\ControLLM\ReservationCoordinator;
use AiCore\Infrastructure\ControLLM\RunLeaseReservations;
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
use AiCore\Infrastructure\Journey\DatabaseTextJourneyRecovery;
use AiCore\Infrastructure\Journey\DatabaseTextLearningJourney;
use AiCore\Infrastructure\Journey\DatabaseTextPilotAdmission;
use AiCore\Infrastructure\Lifecycle\AiLessonSummaryRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\AiRecommendationRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\AiTaskPayloadRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\AiVlmSessionSubjectResolver;
use AiCore\Infrastructure\Lifecycle\AuthorizedPersonalArtifactWriter;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use AiCore\Infrastructure\Lifecycle\CrisisRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\KnowledgeMapRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\LocalAiPartitionRetention;
use AiCore\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use AiCore\Infrastructure\Lifecycle\PrimaryCollectionRetentionPolicy;
use AiCore\Infrastructure\Llm\FakeLlmDriver;
use AiCore\Infrastructure\Llm\LlmDriverManager;
use AiCore\Infrastructure\Metering\TaskFieldsMetering;
use AiCore\Infrastructure\Observations\DatabaseHumanHandoffRepository;
use AiCore\Infrastructure\Persistence\AgentTaskReaderImpl;
use AiCore\Infrastructure\Persistence\AiTaskWriteGuard;
use AiCore\Infrastructure\Persistence\AtRiskStudentsReaderImpl;
use AiCore\Infrastructure\Persistence\KnowledgeMapStoreRepository;
use AiCore\Infrastructure\Persistence\ParentDigestArtifactReaderImpl;
use AiCore\Infrastructure\Registry\AgentDefinitions;
use AiCore\Infrastructure\Run\AgentRunCancellationImpl;
use AiCore\Infrastructure\Run\UnmeteredPaymentGuard;
use AiCore\Infrastructure\Settings\PolicySnapshotSettings;
use AiCore\Infrastructure\Settings\SnapshotRetentionDays;
use AiCore\Infrastructure\Tenancy\AiCoreTenantSqlExemption;
use AiCore\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use AiCore\Infrastructure\Unavailable\CommerceEntitlementPort;
use AiCore\Infrastructure\Unavailable\CommerceReservationsUnavailable;
use AiCore\Infrastructure\Unavailable\ContentLibrarySegmentUnavailable;
use AiCore\Infrastructure\Unavailable\ContentSessionKnowledgeUnavailable;
use AiCore\Infrastructure\Unavailable\ContentTopicResolutionUnavailable;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableAgentRuntimeUsageFeed;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableAssistantTranscriptBridge;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableAssistedProcessProposal;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableAsyncSourceCustody;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableCompleteSolutionPolicy;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableConfirmedActionEffect;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableConsentCascadeAuthority;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableContentTopicTombstone;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableCorpusRetrievalInvalidation;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableGuardianProgressAuthority;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableHumanHandoffReceiver;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLearningExpiryProducer;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonAssignmentSource;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonPackProducer;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonProcessingAdmission;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonSubjectAudience;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonTimetableSlot;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableManagedRuntime;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableObservationDecisionAuthority;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableObservationSourceCustody;
use AiCore\Infrastructure\Unavailable\Domain\UnavailablePedagogicalEvaluationGate;
use AiCore\Infrastructure\Unavailable\Domain\UnavailablePedagogicalReleaseAuthority;
use AiCore\Infrastructure\Unavailable\Domain\UnavailablePedagogicalRuntimePin;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableSchoolAiUsageReadAuthority;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableTextJourneyRecovery;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableTextLearningJourney;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableTextPilotAdmission;
use AiCore\Infrastructure\Unavailable\IdentityConsentHistory;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
use AiCore\Infrastructure\Unavailable\IdentityPrivacyReviewAuthority;
use AiCore\Infrastructure\Unavailable\IdentityStudentAgeReader;
use AiCore\Infrastructure\Unavailable\PlatformErasureReviewSource;
use AiCore\Infrastructure\Unavailable\PlatformRetentionHoldFacts;
use AiCore\Infrastructure\Unavailable\SchoolCrisisStakeholderReader;
use AiCore\Infrastructure\Unavailable\SchoolSchoolMembershipReader;
use AiCore\Infrastructure\Voice\DatabaseLiveVoiceContinuity;
use AiCore\Infrastructure\Voice\Drivers\LoqumVoiceSessionDriver;
use AiCore\Infrastructure\Voice\EdufyLoqumVoicePluginAdapter;
use AiCore\Infrastructure\Voice\FakeVoiceSessionDriver;
use AiCore\Infrastructure\Voice\VoiceDriverManager;
use AiCore\Presentation\Console\ApplyConsentRevocationsCommand;
use AiCore\Presentation\Console\CloseUsageWindowCommand;
use AiCore\Presentation\Console\CreditSpendReportCommand;
use AiCore\Presentation\Console\CrossBorderReportCommand;
use AiCore\Presentation\Console\EnsureAiPartitionsCommand;
use AiCore\Presentation\Console\EvalTutorCommand;
use AiCore\Presentation\Console\ExecuteAiRunsCommand;
use AiCore\Presentation\Console\MaintainAiRunLeasesCommand;
use AiCore\Presentation\Console\ProcessSessionClosuresCommand;
use AiCore\Presentation\Console\ReconcileAiRunsCommand;
use AiCore\Presentation\Console\ReconcileConsentRevocationsCommand;
use AiCore\Presentation\Console\ReconcileCreditsCommand;
use AiCore\Presentation\Console\RunAiDetectorsCommand;
use AiCore\Presentation\Console\SweepAiSessionsCommand;
use AiCore\Presentation\Console\SweepAiTasksCommand;
use AiCore\Presentation\Console\TutorLabRunCommand;
use AiCore\Presentation\Internal\AgentsHandlers;
use AiCore\Presentation\Internal\ArtifactVisibilityHandlers;
use AiCore\Presentation\Internal\ControLlmHandlers;
use AiCore\Presentation\Internal\CrisisParserHandlers;
use AiCore\Presentation\Internal\RunEventsHandlers;
use AiCore\Presentation\Internal\RunRequestsHandlers;
use AiCore\Presentation\Internal\RunsHandlers;
use AiCore\Presentation\Internal\TranscriptAuthorityHandler;
use BackedEnum;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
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
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use KnowKit\ContextCompilers\Domain\CacheSemantics;
use LogicException;
use Symfony\Component\Console\Input\ArgvInput;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class AiCoreServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(EventRegistry::class, static function ($registry) {
            return new readonly class($registry) implements EventRegistry
            {
                public function __construct(private EventRegistry $owner) {}

                public function definition(string $name, int $version): array
                {
                    if ($name === 'ai.usage.window_closed' && $version === 1) {
                        return ['name' => $name, 'schema_version' => 1, 'owner_module' => 'AiCore', 'scope' => 'platform',
                            'class' => EventEnvelopeData::class, 'payload_fields' => [], 'emitters' => ['AiCore'],
                            'subscribers' => ['commerce.source_window_close'], 'status' => 'active', 'cancellable' => false,
                            'deprecated_since' => null, 'replaced_by' => null];
                    }

                    return $this->owner->definition($name, $version);
                }

                public function all(): array
                {
                    return [...$this->owner->all(), $this->definition('ai.usage.window_closed', 1)];
                }

                public function validate(DomainEvent $event): array
                {
                    return $this->owner->validate($event);
                }

                public function subscriber(string $consumerKey): callable
                {
                    return $this->owner->subscriber($consumerKey);
                }
            };
        });
        config(['packman.schema.auto_load_migrations' => false]);
        $this->app->singleton(EdufyTarifflerQuotaDebitAdapter::class, fn ($app) => new CommerceWireQuotaDebitAdapter($this->commerceClient($app)));
        $this->app->bind(MeteredQuotaDebitPort::class, static fn ($app) => $app->make(EdufyTarifflerQuotaDebitAdapter::class));
        $this->app->bind(QuotaDebitPort::class, static fn ($app) => $app->make(EdufyTarifflerQuotaDebitAdapter::class));
        $this->app->bind(RateCardSnapshotPort::class, static fn ($app) => $app->make(RateCardAdminService::class));
        $this->app->bind(ReceiptAttestorPort::class, static fn ($app) => $app->make(ProviderReceiptAttestor::class));
        $this->app->bind(VoiceSessionReconciler::class, static fn ($app) => $app->make(LoqumVoiceSessionDriver::class));
        $this->app->singleton(RateCardManager::class, static fn () => new RateCardManager(DB::connection()));
        $this->app->singleton(ReservationCoordinator::class, static fn ($app) => new ReservationCoordinator(
            DB::connection(),
            $app->make(QuotaDebitPort::class),
            $app->make(RateCardManager::class),
        ));
        $this->app->bind(ReservationCoordinatorPort::class, static fn ($app) => $app->make(ReservationCoordinator::class));
        $this->app->singleton(ReceiptStore::class, static fn () => new ReceiptStore((string) config('aicore.controllm.receipts_path'), DB::connection()));
        $this->app->bind(ReceiptStorePort::class, static fn ($app) => $app->make(ReceiptStore::class));
        $this->app->bind(PersonalArtifactLock::class, SerializePersonalArtifacts::class);
        $this->app->scoped(PersonalArtifactWriter::class, AuthorizedPersonalArtifactWriter::class);
        $this->registerUnavailableAdapters();
        $modulePath = dirname(__DIR__, 3);
        $this->mergeConfigFrom(path: $modulePath.'/config/aicore.php', key: 'aicore');
        $this->mergeConfigFrom($modulePath.'/config/lifecycle-school-directory.php', 'aicore.lifecycle_school_directory');
        $this->registerWire();

        $this->app->singleton(abstract: AgentRegistry::class, concrete: AgentRegistryImpl::class);
        $this->app->scoped(abstract: ResolveEffectiveAutonomy::class, concrete: ResolveEffectiveAutonomy::class);
        $this->app->scoped(abstract: LlmPort::class, concrete: LlmDriverManager::class);
        $this->registerVoice();
        $this->app->scoped(abstract: AiDisclosureService::class, concrete: AiDisclosureService::class);
        $this->app->scoped(abstract: StartDictation::class, concrete: StartDictation::class);
        $this->app->scoped(abstract: RouteDictationDraft::class, concrete: RouteDictationDraft::class);
        $this->app->scoped(abstract: ConfirmDictation::class, concrete: ConfirmDictation::class);
        $this->app->scoped(abstract: MeteringPort::class, concrete: TaskFieldsMetering::class);
        $this->app->scoped(abstract: AgentRunner::class, concrete: StartAgentRun::class);
        $this->app->scoped(abstract: AgentTaskReader::class, concrete: AgentTaskReaderImpl::class);
        $this->app->bind(abstract: AtRiskStudentsReader::class, concrete: AtRiskStudentsReaderImpl::class);
        $this->app->bind(abstract: ParentDigestArtifactReader::class, concrete: ParentDigestArtifactReaderImpl::class);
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
        $this->app->singleton(RuleBasedCrisisFloorDetector::class);
        $this->app->scoped(HumanHandoffRepositoryPort::class,
            DatabaseHumanHandoffRepository::class);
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
        $this->app->scoped(ProfileWriteAdmission::class, ConsentRevocationHandler::class);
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
        $this->app->scoped(abstract: ReadSchoolAiUsage::class, concrete: ReadSchoolAiUsage::class);
        $this->app->scoped(abstract: AvatarAdapterCatalog::class, concrete: NoAvatarAdapterCatalog::class);
        $this->app->scoped(abstract: RussianProductionCalendar::class, concrete: RussianProductionCalendar::class);
        $this->app->scoped(abstract: InteractiveAdapterCatalog::class, concrete: InteractiveAdapterCatalog::class);
        $this->app->scoped(abstract: RegisterRecipientAssessment::class, concrete: RegisterRecipientAssessment::class);
        $this->app->scoped(abstract: RecordRknNotification::class, concrete: RecordRknNotification::class);
        $this->app->scoped(abstract: CrossBorderInteractiveGate::class, concrete: CrossBorderInteractiveGate::class);
        $this->app->scoped(abstract: CrossBorderReport::class, concrete: CrossBorderReport::class);
        $this->app->scoped(abstract: DispatchInteractiveTransfer::class, concrete: DispatchInteractiveTransfer::class);
        $this->app->singleton(abstract: InteractiveTransferPort::class, concrete: RecordingInteractiveTransfer::class);
        $this->app->scoped(AiCoreApplication\Lessons\BindLessonPackContext::class, AiCoreApplication\Lessons\BindLessonPackContext::class);
        $this->app->scoped(AiCoreApplication\Lessons\BindLessonTimetable::class, AiCoreApplication\Lessons\BindLessonTimetable::class);
        $this->app->scoped(AiCoreApplication\Profiles\SchoolOverlayComposer::class, AiCoreApplication\Profiles\SchoolOverlayComposer::class);
        $this->app->scoped(AiCoreApplication\Profiles\PedagogicalProfileReleaseService::class, AiCoreApplication\Profiles\PedagogicalProfileReleaseService::class);
        $this->app->scoped(AiCoreApplication\Observations\LearningObservationLifecycle::class, AiCoreApplication\Observations\LearningObservationLifecycle::class);
        $this->app->scoped(AiCoreApplication\Observations\LearningHumanHandoff::class, AiCoreApplication\Observations\LearningHumanHandoff::class);
        $this->app->scoped(AiCoreApplication\ParentProgress\ReadParentProgressFacts::class, AiCoreApplication\ParentProgress\ReadParentProgressFacts::class);
        $this->app->scoped(AiCoreApplication\Lifecycle\ConsentCascadeDelivery::class, AiCoreApplication\Lifecycle\ConsentCascadeDelivery::class);
        $this->app->scoped(AiCoreApplication\Lifecycle\LearningExpiryNotification::class, AiCoreApplication\Lifecycle\LearningExpiryNotification::class);
        $this->app->scoped(AiCoreApplication\Runtime\BindManagedRuntime::class, AiCoreApplication\Runtime\BindManagedRuntime::class);
        $this->app->scoped(AiCoreApplication\ChatTranscript\VerifyAsyncSourceCustody::class, AiCoreApplication\ChatTranscript\VerifyAsyncSourceCustody::class);
        $this->app->scoped(AiCoreApplication\ChatTranscript\BridgeAssistantTranscript::class, AiCoreApplication\ChatTranscript\BridgeAssistantTranscript::class);
        $this->app->scoped(AiCoreApplication\Journey\OrchestrateTextLearningJourney::class, AiCoreApplication\Journey\OrchestrateTextLearningJourney::class);
        $this->app->scoped(AiCoreApplication\Journey\QualifyTextJourneySafetyAndRecovery::class, AiCoreApplication\Journey\QualifyTextJourneySafetyAndRecovery::class);
        $this->app->scoped(AiCoreApplication\Journey\ManageTextPilotAdmission::class, AiCoreApplication\Journey\ManageTextPilotAdmission::class);
        $this->app->scoped(AiCoreApplication\Routing\RouteMultiDeploymentInvocation::class, AiCoreApplication\Routing\RouteMultiDeploymentInvocation::class);
        $this->app->bindIf(LiveVoiceContinuityPort::class, DatabaseLiveVoiceContinuity::class);
        $this->app->scoped(AiCoreApplication\Voice\CoordinateLiveVoiceContinuity::class, AiCoreApplication\Voice\CoordinateLiveVoiceContinuity::class);
        $this->app->scoped(AiCoreApplication\Actions\ConfirmedActionEffectOrchestrator::class, AiCoreApplication\Actions\ConfirmedActionEffectOrchestrator::class);
        $this->app->scoped(AiCoreApplication\AssistedProcess\AssistedProcessProposalService::class, AiCoreApplication\AssistedProcess\AssistedProcessProposalService::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            if (TutorLabRunCommand::allowed($this->app)) {
                $this->commands([TutorLabRunCommand::class]);
            } elseif ((new ArgvInput)->getFirstArgument() === TutorLabRunCommand::NAME) {
                throw new LogicException(TutorLabRunCommand::FORBIDDEN);
            }
        }

        AiRunIntent::creating(static function (AiRunIntent $intent): void {
            $intent->pricing_decision = 'paid';
            $intent->protocol_version ??= $intent->controllm_plan === null ? 'v1' : 'v2';
            ReserveRunIntent::assertProtocol($intent, $intent->protocol_version);
            ReserveRunIntent::assertTextOnly($intent->agent_code);
        });
        AiTask::creating(ReserveRunIntent::priceTask(...));
        AiRunExecution::creating(ReserveRunIntent::bindExecution(...));

        $this->registerCrisisTransport();
        $this->registerCrisisSlaSnapshot();

        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $exemptions = $this->app->make(TenantSqlOwnerExemptions::class);
        $exemptions->register(new AiCoreTenantSqlExemption);
        $exemptions->register(new AiTaskPayloadRetentionPolicy);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(static::class, 'ai_tasks', 'ai_lesson_summaries', 'ai_recommendations', 'ai_sessions');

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
                CloseUsageWindowCommand::class,
                EnsureAiPartitionsCommand::class,
                RunAiDetectorsCommand::class,
                SweepAiTasksCommand::class,
                ExecuteAiRunsCommand::class,
                MaintainAiRunLeasesCommand::class,
                ProcessSessionClosuresCommand::class,
                ApplyConsentRevocationsCommand::class,
                ReconcileConsentRevocationsCommand::class,
                ReconcileAiRunsCommand::class,
                SweepAiSessionsCommand::class,
                EvalTutorCommand::class,
                ReconcileCreditsCommand::class,
                CreditSpendReportCommand::class,
                CrossBorderReportCommand::class,
            ]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            foreach (AiCoreApplication\Usage\CloseSourceUsageWindow::windows() as $window => $registration) {
                $schedule->command('ai:close-usage-window', [$window, $registration['source_generation'] ?? 1])
                    ->everyFiveMinutes()->withoutOverlapping()->when(static fn () => now()->gte($registration['ends_at']));
            }
            $schedule->job(new EscalateBreachedCrisisWatchdog, 'crisis', 'crisis')->everyMinute();
            $schedule->command('ai:tasks:sweep')->everyMinute()->withoutOverlapping();
            $schedule->command('ai:runs:leases')->everyMinute()->withoutOverlapping()->runInBackground();
            $schedule->command('ai:sessions:sweep')->everyMinute()->withoutOverlapping();
            $schedule->command('ai:consents:apply')->everyMinute()->withoutOverlapping();
        });

        $modulePath = dirname(__DIR__, 3);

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

    private function registerCrisisSlaSnapshot(): void
    {
        AiCrisisEvent::creating(function (AiCrisisEvent $signal): void {
            $seconds = $signal->getAttribute('sla_seconds');
            if (is_int($seconds) && $seconds > 0) {
                return;
            }

            $schoolId = $signal->notification_school_id;
            if ($schoolId === null) {
                $context = $this->app->make(TenantContext::class);
                try {
                    $tenant = $context->isPlatform() ? null : $context->key();
                } catch (LogicException) {
                    // Private signals may be created without an active tenant.
                    $tenant = null;
                }
                $schoolId = $tenant?->type === 'school' ? $tenant->id : null;
            }
            $this->app->make(CrisisSlaMetrics::class)->snapshot($signal, $schoolId);
        });
    }

    private function registerCrisisTransport(): void
    {
        config([
            'queue.connections.crisis' => config('queue.connections.crisis', config('queue.connections.database', []))
                + ['driver' => 'database', 'table' => 'jobs'],
            'queue.connections.crisis.queue' => 'crisis',
            'queue.connections.crisis.after_commit' => true,
            'ai.crisis.on_call' => config('ai.crisis.on_call', ($v = getenv('AI_CRISIS_ON_CALL')) === false ? null : $v),
            'mail.mailers.crisis' => config('mail.mailers.crisis', config('mail.mailers.smtp')),
        ]);
        $this->callAfterResolving('queue', self::routeCrisis(...));
    }

    private static function routeCrisis(QueueManager $manager): void
    {
        foreach ([
            CrisisDetected::class,
            NotificationsCrisisInboxDelivered::class,
            ApplyCrisisInboxReceipt::class,
            ReportCrisisEvent::class,
            EscalateCrisisNotification::class,
            EscalateBreachedCrisisWatchdog::class,
        ] as $class) {
            $manager->route($class, 'crisis', 'crisis');
        }
    }

    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/chatom.php', 'aicore.chatom');
        $this->app->bind(ArtifactVisibility::class, fn (Application $app) => new ArtifactVisibility(
            $app->make(TenantContext::class), $app->make(SchoolMembershipReader::class), $app->make(ConsentService::class),
            $app->make(EntitlementPort::class), $app->make(ErasureReviewSource::class), $this->identityClient($app), $this->schoolClient($app)));
        $this->app->bind(TranscriptAuthority::class, fn (Application $app) => new TranscriptAuthority(
            tenant: $app->make(TenantContext::class), memberships: $app->make(SchoolMembershipReader::class),
            consents: $app->make(ConsentService::class), identity: $this->identityClient($app), community: $this->transcriptCommunityClient(),
        ));
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/wire.php', 'aicore.wire');
        $this->app->bind(ActorPrincipal::class, fn (Application $app) => new HttpActorPrincipal($this->identityClient($app)));
        $this->app->singleton(ContractCatalog::class, fn () => new ContractCatalog($this->wireContractsDir()));
        $this->app->singleton(CredentialStore::class, fn () => new CredentialStore(
            'ai', config('aicore.wire.credentials', []), $this->app->environment('production'),
        ));
        $this->app->singleton(IdempotencyRegistry::class, fn () => new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: (new WireCommand)->getTable(), owner: 'ai',
        ));
        $this->app->singleton(WireKernel::class, function () {
            $catalog = $this->app->make(ContractCatalog::class);
            $handlers = new HandlerRegistry($catalog, 'ai');
            (new ControLlmHandlers(
                $this->identityClient($this->app), $this->schoolClient($this->app), $this->governmentClient($this->app),
            ))->bind($handlers);
            $handlers->bind('ai.runs.events.read', fn ($r) => $this->app->make(RunEventsHandlers::class)->read($r));
            $runs = $this->app->make(RunsHandlers::class);
            $requests = $this->app->make(RunRequestsHandlers::class);
            $handlers->bind('ai.runs.request',
                fn ($request) => $requests->request($request),
                fn ($request) => $requests->authorize($request),
                prepare: fn ($request, $hash, $binding) => $requests->prepare($request, $hash, $binding),
                revalidate: fn ($request) => $requests->revalidate($request),
            );
            $handlers->bind('ai.runs.read', fn ($request) => $runs->read($request));
            $handlers->bind('ai.artifacts.visibility', fn ($request) => $this->app->make(ArtifactVisibilityHandlers::class)->read($request));
            $handlers->bind('ai.chat_transcript.authority', fn ($request) => $this->app->make(TranscriptAuthorityHandler::class)->read($request));
            $handlers->bind('ai.agents.read', fn ($request) => $this->app->make(AgentsHandlers::class)->read($request));
            $handlers->bind('ai.crisis_detection_parser.parse', fn ($request) => $this->app->make(CrisisParserHandlers::class)->parse($request));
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
        $this->app->bind(SessionLearningContext::class, function (Application $app): SessionLearningContext {
            $identity = $this->identityClient($app);

            return new SessionLearningContext($app->make(TenantContext::class),
                $app->make(SchoolMembershipReader::class), $app->make(ConsentService::class),
                $identity === null ? null : new PrincipalClient($identity));
        });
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
        $this->app->bind(ErasureReviewSource::class, function (Application $app): ErasureReviewSource {
            $url = getenv('AI_PLATFORM_URL');
            $secret = getenv('AI_PLATFORM_CREDENTIAL');
            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return new PlatformErasureReviewSource;
            }

            return new HttpErasureReviewSource(
                new WireClient(new ContractCatalog($this->wireContractsDir()),
                    new OwnerEndpoint('ai', 'platform', $url, $secret, ! $app->environment('production'))),
                $app->make(TenantContext::class));
        });
        $this->app->bind(RetentionHoldFacts::class, PlatformRetentionHoldFacts::class);
        // commerce.ledger.read / reservations.* / entitlements.check over one consolidated Commerce client (AI_COMMERCE_URL/_CREDENTIAL);
        // an unset endpoint binds the named Unavailable adapter, which fails closed before any IO.
        $this->app->bind(CreditLedgerQuery::class, fn (Application $app): CreditLedgerQuery => $this->billingClient($app) ?? new CommerceCreditLedgerQuery);
        $this->app->bind(LifecycleSchoolDirectory::class, fn (): LifecycleSchoolDirectory => $this->acknowledgedSchoolDirectory($this->app));
        $this->app->bind(EntitlementPort::class, fn (Application $app): EntitlementPort => $this->billingClient($app) ?? new CommerceEntitlementPort);
        $this->app->bind(PartitionRetentionPort::class, LocalAiPartitionRetention::class);
        $this->app->bind(PartitionMaintenance::class, LocalAiPartitionRetention::class);
        $this->app->bind(RetentionDays::class, SnapshotRetentionDays::class);
        $this->app->bind(CrisisStakeholderReader::class, function (Application $app): CrisisStakeholderReader {
            $client = $this->schoolClient($app);

            return $client === null ? new SchoolCrisisStakeholderReader : new HttpCrisisStakeholderReader($client, $app->make(TenantContext::class));
        });
        $this->app->when(MaintainRunLeases::class)->needs(CommerceReservations::class)->give(fn ($app) => new RunLeaseReservations($app->make(CommerceReservations::class), $app->make(EdufyTarifflerQuotaDebitAdapter::class)));
        $this->app->bind(CommerceReservations::class, fn (Application $app): CommerceReservations => $this->billingClient($app) ?? new CommerceReservationsUnavailable);
        // Paid runs always use intents; an unconfigured Commerce client refuses admission.
        $this->app->bind(RunIntentGate::class, fn (Application $app): RunIntentGate => new RunIntentGate(
            $app->make(RecordRunIntent::class), new ReserveRunIntent($app->make(CommerceReservations::class), 'v1')));
        // Content-owned reads use named unavailable adapters when no owning Content binding is configured.
        $this->app->bind(MaterialPassageReader::class, function (Application $app, array $parameters): MaterialPassageReader {
            $context = $parameters['context'] ?? null;
            if (! $context instanceof CallContext) {
                throw new CapabilityUnavailable('ai.content.material_passage.read', 'content', 'actor_context_required');
            }
            $url = getenv('AI_CONTENT_URL');
            $secret = getenv('AI_CONTENT_CREDENTIAL');
            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                throw new CapabilityUnavailable('ai.content.material_passage.read', 'content', 'owning_protocol_not_configured');
            }

            return new HttpMaterialPassageReader(
                new WireClient(new ContractCatalog($this->wireContractsDir()),
                    new OwnerEndpoint('ai', 'content', $url, $secret, ! $app->environment('production'))),
                $app->make(TenantContext::class), $context);
        });
        $this->app->bindIf(TopicResolutionPort::class, ContentTopicResolutionUnavailable::class);
        $this->app->bindIf(SessionKnowledgePort::class, ContentSessionKnowledgeUnavailable::class);
        $this->app->bindIf(LibrarySegmentPort::class, ContentLibrarySegmentUnavailable::class);
        $this->app->bindIf(SchoolAiUsageReadAuthorityPort::class, UnavailableSchoolAiUsageReadAuthority::class);
        $this->app->bindIf(AgentRuntimeUsageFeedPort::class, UnavailableAgentRuntimeUsageFeed::class);
        $this->app->bindIf(ProviderMonetaryCostPort::class, ControLlmMonetaryCostReader::class);
        $this->app->bindIf(LessonPackProducerPort::class, UnavailableLessonPackProducer::class);
        $this->app->bindIf(LessonSubjectAudiencePort::class, UnavailableLessonSubjectAudience::class);
        $this->app->bindIf(LessonTimetableSlotPort::class, UnavailableLessonTimetableSlot::class);
        $this->app->bindIf(LessonAssignmentSourcePort::class, UnavailableLessonAssignmentSource::class);
        $this->app->bindIf(CompleteSolutionPolicyPort::class, UnavailableCompleteSolutionPolicy::class);
        $this->app->bindIf(LessonProcessingAdmissionPort::class, UnavailableLessonProcessingAdmission::class);
        $this->bindTextAdapter('pedagogical_release_authority', PedagogicalReleaseAuthorityPort::class,
            DatabaseTextPilotAdmission::class, UnavailablePedagogicalReleaseAuthority::class);
        $this->bindTextAdapter('pedagogical_evaluation_gate', PedagogicalEvaluationGatePort::class,
            DatabaseTextPilotAdmission::class, UnavailablePedagogicalEvaluationGate::class);
        $this->bindTextAdapter('pedagogical_runtime_pin', PedagogicalRuntimePinPort::class,
            AgenToolsManagedRuntimeAdapter::class, UnavailablePedagogicalRuntimePin::class);
        $this->bindTextAdapter('observation_decision_authority', ObservationDecisionAuthorityPort::class,
            DatabaseTextPilotAdmission::class, UnavailableObservationDecisionAuthority::class);
        $this->bindTextAdapter('observation_source_custody', ObservationSourceCustodyPort::class,
            ContentSourceCustodyClient::class, UnavailableObservationSourceCustody::class);
        $this->bindTextAdapter('human_handoff_receiver', HumanHandoffReceiverPort::class,
            MessengerHttpTranscriptBridge::class, UnavailableHumanHandoffReceiver::class);
        $this->app->bindIf(GuardianProgressAuthorityPort::class, UnavailableGuardianProgressAuthority::class);
        $this->app->bindIf(ConsentCascadeAuthorityPort::class, UnavailableConsentCascadeAuthority::class);
        $this->app->bindIf(ContentTopicTombstonePort::class, UnavailableContentTopicTombstone::class);
        $this->app->bindIf(LearningExpiryProducerPort::class, UnavailableLearningExpiryProducer::class);
        $this->bindTextAdapter('managed_runtime', ManagedRuntimePort::class,
            AgenToolsManagedRuntimeAdapter::class, UnavailableManagedRuntime::class);
        $this->bindTextAdapter('async_source_custody', AsyncSourceCustodyPort::class,
            ContentSourceCustodyClient::class, UnavailableAsyncSourceCustody::class);
        $this->bindTextAdapter('assistant_transcript_bridge', AssistantTranscriptBridgePort::class,
            MessengerHttpTranscriptBridge::class, UnavailableAssistantTranscriptBridge::class);
        $this->bindTextAdapter('text_learning_journey', TextLearningJourneyPort::class,
            DatabaseTextLearningJourney::class, UnavailableTextLearningJourney::class);
        $this->bindTextAdapter('text_journey_recovery', TextJourneyRecoveryPort::class,
            DatabaseTextJourneyRecovery::class, UnavailableTextJourneyRecovery::class);
        $this->bindTextAdapter('text_pilot_admission', TextPilotAdmissionPort::class,
            DatabaseTextPilotAdmission::class, UnavailableTextPilotAdmission::class);
        $this->app->bindIf(MultiDeploymentRoutingPort::class, ControLlmMultiDeploymentRouter::class);
        if (config('aicore.prompt_cache_enabled', filter_var(getenv('AICORE_PROMPT_CACHE_ENABLED') ?: false, FILTER_VALIDATE_BOOL)) === true) {
            $this->app->scoped(HmacPromptPrefixCache::class, static fn (Application $app): HmacPromptPrefixCache => new HmacPromptPrefixCache(
                CacheSemantics::LocalRadixPrefix,
                $app->make(Repository::class),
                $app->make(Canonicalizer::class),
            ));
        }
        $this->app->bindIf(CorpusRetrievalInvalidationPort::class, UnavailableCorpusRetrievalInvalidation::class);
        $this->app->scoped(AiCoreApplication\Corpus\RetrieveAndInvalidateCorpus::class, AiCoreApplication\Corpus\RetrieveAndInvalidateCorpus::class);
        $this->app->bindIf(ConfirmedActionEffectPort::class, UnavailableConfirmedActionEffect::class);
        $this->app->bindIf(AssistedProcessProposalPort::class, UnavailableAssistedProcessProposal::class);
        $this->app->bind(PaymentGuardPort::class, static fn (Application $app): PaymentGuardPort => $app->make(
            config('aicore.paid_profile_enabled') === true
                ? AiCoreApplication\Run\RunPaymentGuard::class
                : UnmeteredPaymentGuard::class
        ));
        $this->app->bind(AiCoreApplication\Cost\LeafCostLedgerService::class,
            static fn () => new AiCoreApplication\Cost\LeafCostLedgerService(DB::connection()));
        $this->app->scoped(HashProfileVerifier::class, static fn () => new HashProfileVerifier);
        $this->app->bind(CanonicalJson::class, fn (Application $app) => $this->canonicalJson($app, false));
        // Only the platform hasher owns the envelope. Ordinary JCS never rewrites user objects.
        $this->app->bind(CanonicalHasher::class, fn (Application $app) => new CanonicalHasher($this->canonicalJson($app, true), $app->make(HashProfileVerifier::class)));
        $this->app->bind(ReadContextCompiler::class, function (Application $app): ReadContextCompiler {
            foreach ([ContextAccess::class, DeploymentAccess::class] as $port) {
                if (! $app->bound($port)) {
                    throw new CapabilityUnavailable('ai.agentools.context', 'ai', 'current_host_policy_not_configured');
                }
            }

            return new ReadContextCompiler(
                $app->make(ContextAccess::class),
                $app->make(CanonicalHasher::class),
                $app->make(DeploymentAccess::class),
            );
        });
    }

    /**
     * @param  class-string  $port
     * @param  class-string  $enabled
     * @param  class-string  $disabled
     */
    private function bindTextAdapter(string $flag, string $port, string $enabled, string $disabled): void
    {
        $this->app->bindIf($port, static fn (Application $app) => $app->make(
            config('aicore.real_adapters.'.$flag) === true ? $enabled : $disabled
        ));
    }

    private function registerVoice(): void
    {
        $enabled = config('aicore.voice.loqum_enabled', filter_var(getenv('VOICE_LOQUM_ENABLED') ?: false, FILTER_VALIDATE_BOOL)) === true;
        $this->app->singleton(FakeVoiceSessionDriver::class);
        if ($enabled) {
            config([
                'aicore.voice.profile' => config('aicore.voice.profile', ($v = getenv('VOICE_LOQUM_PROFILE')) === false ? null : $v),
                'aicore.voice.pricing_decision' => config('aicore.voice.pricing_decision', ($v = getenv('VOICE_LOQUM_PRICING_DECISION')) === false ? null : $v),
            ]);
            $this->app->scopedIf(VoicePluginPort::class, static function (): VoicePluginPort {
                // The pinned platform checkout ships the bot client separately from agentools/sdk.
                $clientClass = 'AgenTools\\Bot\\LoqumVoiceClient';
                if (! class_exists($clientClass)) {
                    $client = base_path('../../.private/agentools-platform/packages/agentools-bot/src/LoqumVoiceClient.php');
                    if (! is_file($client)) {
                        throw new LogicException('Loqum voice/1 client unavailable.');
                    }
                    require_once $client;
                }

                $client = (new \ReflectionClass($clientClass))->newInstance(
                    (string) config('aicore.providers.loqum.url'),
                    (string) config('aicore.providers.loqum.credential'),
                );
                assert($client instanceof VoicePluginPort);

                return $client;
            });
        }
        $this->app->scoped(LoqumVoiceSessionDriver::class, static fn (Application $app) => new LoqumVoiceSessionDriver($enabled ? $app->make(VoicePluginPort::class) : null,
            $app->make(EdufyLoqumVoicePluginAdapter::class)));
        $this->app->scoped(VoiceSessionPort::class, static function (Application $app) use ($enabled): VoiceSessionPort {
            $driver = config('aicore.voice.driver');
            if ($enabled && in_array($driver, [null, '', 'loqum'], true)) {
                return $app->make(LoqumVoiceSessionDriver::class);
            }

            return $app->make(VoiceDriverManager::class);
        });
    }

    private function canonicalJson(Application $app, bool $hashEnvelope): CanonicalJson
    {
        return new class($app->make(SdkCanonicalJson::class), $app->make(HashProfileVerifier::class), $hashEnvelope) implements CanonicalJson
        {
            public function __construct(private SdkCanonicalJson $sdk,
                private HashProfileVerifier $profiles, private bool $hashEnvelope) {}

            public function canonicalize(mixed $value): string
            {
                if ($this->hashEnvelope && is_array($value) && ($value['revision'] ?? null) === 'platform/v1') {
                    unset($value['revision']);
                    $value['hash_domain'] = HashProfileVerifier::HASH_DOMAIN_V1;
                }

                return $this->sdk->canonicalize($value);
            }

            public function canonicalizeJson(string $json): string
            {
                try {
                    return $this->profiles->canonicalizeJson($json);
                } catch (\InvalidArgumentException $error) {
                    throw new CanonicalizationException($error->getMessage(), previous: $error);
                }
            }
        };
    }

    /** Dedicated ACK read credential; no inventory or deletion authority. */
    private function acknowledgedSchoolDirectory(Application $app): HttpAcknowledgedLifecycleSchoolDirectory
    {
        $capability = 'ai.platform.lifecycle_school_directory.read';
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

        return new HttpAcknowledgedLifecycleSchoolDirectory($app->make(WireClient::class, [
            'catalog' => new ContractCatalog($this->wireContractsDir()),
            'endpoint' => new OwnerEndpoint('ai', 'platform', $url, $secret, testing: $app->environment('local', 'testing')),
        ]), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose,
        ]));
    }

    private function billingClient(Application $app): ?HttpBillingClient
    {
        $client = $this->commerceClient($app);

        return $client === null ? null : new HttpBillingClient($client, $app->make(TenantContext::class));
    }

    private function commerceClient(Application $app): ?WireClient
    {
        [$url, $secret] = $this->commerceWire();

        if ($url === null || $secret === null) {
            return null;
        }

        return new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('ai', 'commerce', $url, $secret, ! $app->environment('production')));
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

    private function governmentClient(Application $app): ?WireClient
    {
        $url = getenv('AI_GOVERNMENT_URL');
        $secret = getenv('AI_GOVERNMENT_CREDENTIAL');

        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }

        return new WireClient(new ContractCatalog($this->wireContractsDir()), new OwnerEndpoint('ai', 'government', $url, $secret, ! $app->environment('production')));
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

    private function transcriptCommunityClient(): ?WireClient
    {
        $url = config('aicore.chatom.community_url');
        $secret = config('aicore.chatom.community_credential');

        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }

        return new WireClient(new ContractCatalog($this->wireContractsDir()),
            new OwnerEndpoint('ai', 'community', $url, $secret, ! $this->app->environment('production')));
    }

    /** Contracts directory of the deployed image (EDUFY_WIRE_CONTRACTS) or of the workspace checkout. */
    private function wireContractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');

        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 6).'/contracts';
    }
}
