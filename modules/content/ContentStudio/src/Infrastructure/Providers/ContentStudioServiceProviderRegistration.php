<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Providers;

use BackedEnum;
use ContentStudio\Application as ContentStudioApplication;
use ContentStudio\Application\Content\Classification\ClassifyModuleAge;
use ContentStudio\Application\Content\Classification\CourseAgeRating;
use ContentStudio\Application\Content\Library\ResolveLibrarySegment;
use ContentStudio\Application\Content\Manifest\BuildProductionManifest;
use ContentStudio\Application\Content\Manifest\CollectModuleProductionSnapshot;
use ContentStudio\Application\Content\Manifest\ProductionLogView;
use ContentStudio\Application\Content\Pipeline\AssembleModule;
use ContentStudio\Application\Content\Pipeline\ContentAssemblyFromAiOutput;
use ContentStudio\Application\Content\Pipeline\ContentConsistencyFromAiOutput;
use ContentStudio\Application\Content\Pipeline\ContentEvents;
use ContentStudio\Application\Content\Pipeline\ContentModuleGuards;
use ContentStudio\Application\Content\Pipeline\ContentModulePipelineActions;
use ContentStudio\Application\Content\Pipeline\ContentModuleStateChanges;
use ContentStudio\Application\Content\Pipeline\ContentScriptFromAiOutput;
use ContentStudio\Application\Content\Pipeline\DecomposeCourse;
use ContentStudio\Application\Content\Pipeline\DispatchGenerationJobs;
use ContentStudio\Application\Content\Pipeline\EstimateProductionCost;
use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;
use ContentStudio\Application\Content\Pipeline\GenerateScript;
use ContentStudio\Application\Content\Pipeline\GenerateStoryboard;
use ContentStudio\Application\Content\Pipeline\RejectModule;
use ContentStudio\Application\Content\Pipeline\RequirePipelineActor;
use ContentStudio\Application\Content\Pipeline\ResolveStyleProfile;
use ContentStudio\Application\Content\Pipeline\RestartModule;
use ContentStudio\Application\Content\Pipeline\RetryGenerationJob;
use ContentStudio\Application\Content\Pipeline\RunConsistencyCheck;
use ContentStudio\Application\Content\Pipeline\SelectTemplate;
use ContentStudio\Application\Content\Pipeline\SubmitForQa;
use ContentStudio\Application\Content\Providers\CrossBorderTransferGate;
use ContentStudio\Application\Content\Providers\DispatchVidGenerationJob;
use ContentStudio\Application\Content\Providers\ResolveProvider;
use ContentStudio\Application\Content\Publication\ArchiveModule;
use ContentStudio\Application\Content\Publication\ModulePublicationActions;
use ContentStudio\Application\Content\Publication\ModulePublicationContext;
use ContentStudio\Application\Content\Publication\PrepareModulePublication;
use ContentStudio\Application\Content\Publication\PublicationGuards;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Application\Knowledge\IsPretrainingSatisfied;
use ContentStudio\Application\Knowledge\KbCandidateQuery;
use ContentStudio\Application\Knowledge\KbResolver;
use ContentStudio\Application\Knowledge\Legal\KbSourceLegalStateChanges;
use ContentStudio\Application\Knowledge\Publication\KbEntryStateChanges;
use ContentStudio\Application\Knowledge\Publication\KbPublishContext;
use ContentStudio\Application\Knowledge\Publication\KbSubmitPrescreenContext;
use ContentStudio\Application\Knowledge\RecordPretrainingCompletion;
use ContentStudio\Application\Knowledge\ResolveTopicByKey;
use ContentStudio\Application\Knowledge\Rights\MaterialRightsLifecycleService;
use ContentStudio\Application\Lifecycle\ContentErasureHandler;
use ContentStudio\Application\Lifecycle\ContentRetentionHandler;
use ContentStudio\Application\Lifecycle\ErasureHandler;
use ContentStudio\Application\Lifecycle\RetentionHandler;
use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\LibrarySegmentPort;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Application\Ports\Ai\PublishedModuleReader;
use ContentStudio\Application\Ports\Ai\SessionKnowledgePort;
use ContentStudio\Application\Ports\Ai\TopicResolutionPort;
use ContentStudio\Application\Ports\Commerce\CreditReservationRelease;
use ContentStudio\Application\Ports\Commerce\CreditReservations;
use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use ContentStudio\Application\Ports\Identity\AnonymizedActors;
use ContentStudio\Application\Ports\Knowledge\KbCacheInvalidatorPort;
use ContentStudio\Application\Ports\Knowledge\KbWithdrawalCache;
use ContentStudio\Application\Ports\Knowledge\MaterialOriginalCustodyPort;
use ContentStudio\Application\Ports\Knowledge\MaterialRightsAuthorityPort;
use ContentStudio\Application\Ports\Moderation\HeldPrescreenQueue;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Application\Ports\Platform\DataLifecycleRegistry;
use ContentStudio\Application\Ports\Platform\EventOutboxReader;
use ContentStudio\Application\Ports\Platform\RetentionDays;
use ContentStudio\Application\Ports\Platform\ScopeLevelRegistry;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Application\Ports\School\ClassDirectory;
use ContentStudio\Contracts\FilesBinding\ContentOriginalFilesBindingPort;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Contracts\KnowKit\KnowKitBookExtractionPort;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Contracts\PretrainingGate;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Fsm\ContentModuleMachine;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleRevisionWithdrawal;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Clients\Ai\HttpAgentRuns;
use ContentStudio\Infrastructure\Clients\Commerce\HttpCreditReservations;
use ContentStudio\Infrastructure\Clients\Commerce\HttpEntitlementPort;
use ContentStudio\Infrastructure\Clients\Moderation\HttpHeldPrescreenQueue;
use ContentStudio\Infrastructure\Clients\Moderation\HttpPublicationPrescreen;
use ContentStudio\Infrastructure\Clients\School\HttpClassDirectory;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use ContentStudio\Infrastructure\Content\PublishedModuleEloquentReader;
use ContentStudio\Infrastructure\KnowKit\AtomicFormulaGraphemeGuard;
use ContentStudio\Infrastructure\KnowKit\DirectKnowKitRetrievalAdapter;
use ContentStudio\Infrastructure\Knowledge\CachedKbResolver;
use ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator;
use ContentStudio\Infrastructure\Knowledge\KbCacheKey;
use ContentStudio\Infrastructure\Knowledge\LegalPublicationGateImpl;
use ContentStudio\Infrastructure\Knowledge\SessionKnowledgeAdapter;
use ContentStudio\Infrastructure\Knowledge\TopicResolutionAdapter;
use ContentStudio\Infrastructure\Lifecycle\ContentAttributionSubjectResolver;
use ContentStudio\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use ContentStudio\Infrastructure\Moderation\KbPrescreenAdapter;
use ContentStudio\Infrastructure\Outbox\OwnEventOutboxReader;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use ContentStudio\Infrastructure\Settings\PolicySnapshotSettings;
use ContentStudio\Infrastructure\Settings\SnapshotRetentionDays;
use ContentStudio\Infrastructure\StateMachine\KbEntryStatusMachine;
use ContentStudio\Infrastructure\StateMachine\KbSourceLegalMachine;
use ContentStudio\Infrastructure\Tenancy\ContentStudioTenantSqlExemption;
use ContentStudio\Infrastructure\Unavailable\AiAgentRunner;
use ContentStudio\Infrastructure\Unavailable\AiAgentTaskReader;
use ContentStudio\Infrastructure\Unavailable\AiProductionProvenance;
use ContentStudio\Infrastructure\Unavailable\CommerceCreditReservationRelease;
use ContentStudio\Infrastructure\Unavailable\CommerceCreditReservations;
use ContentStudio\Infrastructure\Unavailable\CommerceEntitlementPort;
use ContentStudio\Infrastructure\Unavailable\Domain\AzguardMaterialRightsAuthority;
use ContentStudio\Infrastructure\Unavailable\Domain\UnavailableContentOriginalFilesBinding;
use ContentStudio\Infrastructure\Unavailable\Domain\UnavailableKnowKitBookExtraction;
use ContentStudio\Infrastructure\Unavailable\Domain\VaulterMaterialOriginalCustody;
use ContentStudio\Infrastructure\Unavailable\IdentityAnonymizedActors;
use ContentStudio\Infrastructure\Unavailable\PlatformScopeLevelRegistry;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolvers;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;
use LogicException;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class ContentStudioServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/billing.php', 'contentstudio.billing');
        $this->registerUnavailableAdapters();
        $this->app->register(ContentTranscriptServiceProvider::class);
        $this->app->singleton(KbCacheKey::class);
        // The guarded store belongs to the active tenant generation, never to the singleton.
        $this->app->singleton(KbCacheInvalidator::class, fn (Application $app) => new KbCacheInvalidator(
            cache: null,
            keys: $app->make(KbCacheKey::class),
        ));
        $this->app->bind(abstract: KbCacheInvalidatorPort::class, concrete: KbCacheInvalidator::class);
        $this->app->bind(KbWithdrawalCache::class, fn (Application $app): KbWithdrawalCache => $app->make(KbCacheInvalidator::class));
        $this->app->singleton(KbCandidateQuery::class);
        $this->app->singleton(KbResolver::class);
        $this->app->scoped(
            abstract: KbResolverPort::class,
            concrete: fn (Application $app): CachedKbResolver => new CachedKbResolver(
                inner: $app->make(KbResolver::class),
                keys: $app->make(KbCacheKey::class),
            ),
        );
        $this->app->scoped(abstract: LegalPublicationGate::class, concrete: LegalPublicationGateImpl::class);
        $this->app->scoped(abstract: ResolveTopicByKey::class, concrete: ResolveTopicByKey::class);
        $this->app->scoped(abstract: TopicResolutionPort::class, concrete: TopicResolutionAdapter::class);
        $this->app->scoped(abstract: PretrainingGate::class, concrete: IsPretrainingSatisfied::class);
        $this->app->scoped(abstract: PublishedModuleReader::class, concrete: PublishedModuleEloquentReader::class);
        $this->app->scoped(abstract: SessionKnowledgePort::class, concrete: SessionKnowledgeAdapter::class);
        $this->app->scoped(abstract: LibrarySegmentPort::class, concrete: ResolveLibrarySegment::class);
        $this->app->scoped(abstract: RecordPretrainingCompletion::class, concrete: RecordPretrainingCompletion::class);
        $this->app->scoped(abstract: KbPrescreenAdapter::class);
        $this->app->scoped(abstract: KbSubmitPrescreenContext::class);
        $this->app->scoped(abstract: KbPublishContext::class);
        $this->app->scoped(abstract: CollectModuleProductionSnapshot::class);
        $this->app->scoped(abstract: BuildProductionManifest::class);
        $this->app->scoped(abstract: ProductionLogView::class);
        $this->app->scoped(abstract: ClassifyModuleAge::class);
        $this->app->scoped(abstract: CourseAgeRating::class);
        $this->app->scoped(abstract: ModulePublicationContext::class);
        $this->app->scoped(abstract: PublicationGuards::class);
        $this->app->scoped(abstract: ModulePublicationActions::class);
        $this->app->scoped(abstract: PublishModule::class);
        $this->app->scoped(abstract: ArchiveModule::class);
        $this->app->singleton(ProviderRegistry::class);
        $this->app->scoped(abstract: ResolveProvider::class);
        $this->app->scoped(abstract: CrossBorderTransferGate::class);
        $this->app->scoped(abstract: DispatchVidGenerationJob::class);
        $this->app->scoped(abstract: ContentEvents::class);
        $this->app->scoped(abstract: ContentModuleGuards::class);
        $this->app->scoped(abstract: ContentModulePipelineActions::class);
        $this->app->scoped(abstract: ContentModuleStateChanges::class);
        $this->app->scoped(abstract: FireContentModuleEdge::class);
        $this->app->scoped(abstract: SelectTemplate::class);
        $this->app->scoped(abstract: ResolveStyleProfile::class);
        $this->app->scoped(abstract: EstimateProductionCost::class);
        $this->app->scoped(abstract: AgentRunnerGateway::class);
        $this->app->scoped(abstract: DecomposeCourse::class);
        $this->app->scoped(abstract: ContentScriptFromAiOutput::class);
        $this->app->scoped(abstract: ContentConsistencyFromAiOutput::class);
        $this->app->scoped(abstract: ContentAssemblyFromAiOutput::class);
        $this->app->scoped(abstract: RequirePipelineActor::class);
        $this->app->scoped(abstract: GenerateScript::class);
        $this->app->scoped(abstract: GenerateStoryboard::class);
        $this->app->scoped(abstract: DispatchGenerationJobs::class);
        $this->app->scoped(abstract: RunConsistencyCheck::class);
        $this->app->scoped(abstract: AssembleModule::class);
        $this->app->scoped(abstract: SubmitForQa::class);
        $this->app->scoped(abstract: RejectModule::class);
        $this->app->scoped(abstract: RestartModule::class);
        $this->app->scoped(abstract: RetryGenerationJob::class);
        $this->app->scoped(abstract: MaterialRightsLifecycleService::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new ContentStudioTenantSqlExemption);
        $modulePath = dirname(__DIR__, 3);

        // School scopes are scalar owner references until C1/C4 integration.

        KbEntry::saved(function (KbEntry $entry): void {
            if ($entry->status === KbEntryStatus::Published || $entry->getOriginal('status') === KbEntryStatus::Published->value) {
                app(KbCacheInvalidator::class)->touchTopic(topicId: $entry->topic_id);
            }
        });
        KbEntry::deleted(function (KbEntry $entry): void {
            if ($entry->status === KbEntryStatus::Published) {
                app(KbCacheInvalidator::class)->touchTopic(topicId: $entry->topic_id);
            }
        });

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $this->app->make(ContentProviderBootstrap::class)->registerDefaults();

        $machines = $this->app->make(StateMachineRegistrar::class);
        $stateChanges = $this->app->make(KbSourceLegalStateChanges::class);
        $entryStateChanges = $this->app->make(KbEntryStateChanges::class);
        $machines->register(
            subjectType: 'kb_source',
            modelClass: KbSource::class,
            edges: $this->app->make(KbSourceLegalMachine::class)->transitions(),
            carrier: new NamedStateCarrier(
                fields: ['legal_status', 'legal_reviewed_by', 'legal_reviewed_at', 'legal_review_notes', 'public_domain_basis', 'license_basis'],
                read: static fn (array $snapshot): string => self::stateString($snapshot['legal_status'] ?? null),
                changes: static fn (string $target, array $payload): array => $stateChanges->apply(target: $target, payload: $payload),
            ),
        );
        $lifecycleRegistry = $this->app->make(LifecycleRegistrar::class);
        $this->app->make(PersonalDataSubjectResolvers::class)->register(new ContentAttributionSubjectResolver);
        RetentionHandler::register(registry: $lifecycleRegistry);
        ContentRetentionHandler::register(registry: $lifecycleRegistry);
        $statusBypass = $this->app->make(StateMachineRegistry::class);
        $statusBypass->registerStatusWriteBypass(class: ErasureHandler::class, method: 'erase');
        $statusBypass->registerStatusWriteBypass(class: ContentErasureHandler::class, method: 'erase');
        $statusBypass->registerStatusWriteBypass(class: PrepareModulePublication::class, method: 'execute');

        $machines->register(
            subjectType: 'kb_entry',
            modelClass: KbEntry::class,
            edges: $this->app->make(KbEntryStatusMachine::class)->transitions(),
            carrier: new NamedStateCarrier(
                fields: ['status', 'moderated_by', 'moderated_at', 'version', 'published_basis_id'],
                read: static fn (array $snapshot): string => self::stateString($snapshot['status'] ?? null),
                changes: static fn (string $target, array $payload): array => $entryStateChanges->apply(target: $target, payload: $payload),
            ),
        );

        $machines->register(
            subjectType: 'cnt_module',
            modelClass: CntModule::class,
            edges: $this->app->make(ContentModuleMachine::class)->transitions(resolve: fn (): ContentModuleMachine => $this->app->make(ContentModuleMachine::class)),
            carrier: new NamedStateCarrier(
                fields: ['status', 'production_manifest'],
                read: static fn (array $snapshot): string => self::stateString($snapshot['status'] ?? null),
                changes: static function (string $target, array $payload): array {
                    if ($target === ContentModuleStatus::Archived->value && is_string($payload['withdrawal_id'] ?? null)
                        && CntModuleRevisionWithdrawal::query()->whereKey($payload['withdrawal_id'])
                            ->where('event_id', $payload['event_id'] ?? null)->where('effect', 'withdrawn')->exists()) {
                        return ['status' => $target];
                    }
                    OwnerAdmission::require('content.publication.state_changes');

                    return app(ContentModuleStateChanges::class)->apply(target: $target, payload: $payload);
                },
            ),
        );
    }

    private static function stateString(mixed $status): string
    {
        if ($status instanceof BackedEnum) {
            $status = $status->value;
        }
        if (! is_string($status) || $status === '') {
            throw new LogicException('State machine snapshot requires a non-empty string state.');
        }

        return $status;
    }

    private function aiRuns(mixed $context): HttpAgentRuns
    {
        if (! $context instanceof CallContext) {
            throw new CapabilityUnavailable('content.ai', 'ai', 'wire:forbidden:not_applied');
        }
        $tenant = $this->app->make(TenantContext::class);
        $key = $tenant->key();
        $purpose = Arr::get($context->scope, 'purpose');
        if ($key->type !== 'school' || Arr::get($context->scope, 'type') !== 'school'
            || Arr::get($context->scope, 'owner') !== 'ai' || Arr::get($context->scope, 'id') !== $key->id
            || ! in_array($purpose, ['runs.request', 'runs.read', 'agents.read'], true)
            || ($purpose !== 'agents.read' && ($context->actorCredential === null || trim($context->actorCredential) === ''))) {
            throw new CapabilityUnavailable('content.ai', 'ai', 'wire:forbidden:not_applied');
        }
        $url = getenv('CONTENT_AI_URL');
        $secret = getenv('CONTENT_AI_CREDENTIAL');
        if (! is_string($url) || trim($url) === '' || ! is_string($secret) || strlen(trim($secret)) < 32) {
            throw new CapabilityUnavailable('content.ai', 'ai', 'wire:unavailable:not_applied');
        }

        return new HttpAgentRuns($this->app->make(WireClient::class, [
            'catalog' => new ContractCatalog($this->wireContractsDir()),
            'endpoint' => new OwnerEndpoint('content', 'ai', $url, $secret, ! $this->app->environment('production')),
        ]), $tenant, $context);
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(AgentTaskReader::class, function (Application $app, array $parameters): AgentTaskReader {
            if (array_key_exists('context', $parameters)) {
                return $this->aiRuns($parameters['context']);
            }

            // Endpoint configuration authenticates the service only. Task disclosure also needs the
            // caller's current AI-audience actor credential; never infer one from an ambient header.
            return new AiAgentTaskReader;
        });
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(EntitlementPort::class, function (Application $app): EntitlementPort {
            $url = getenv('CONTENT_COMMERCE_URL');
            $secret = getenv('CONTENT_COMMERCE_CREDENTIAL');
            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return new CommerceEntitlementPort;
            }

            return new HttpEntitlementPort(
                new WireClient(new ContractCatalog($this->wireContractsDir()),
                    new OwnerEndpoint('content', 'commerce', $url, $secret, ! $app->environment('production'))),
                $app->make(TenantContext::class),
            );
        });
        $this->app->bind(ScopeLevelRegistry::class, PlatformScopeLevelRegistry::class);
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bind(RetentionDays::class, SnapshotRetentionDays::class);
        // A persisted caller context explicitly selects the consolidated contracts; defaults await cutover evidence.
        foreach ([AgentRunner::class => AiAgentRunner::class, ProductionProvenance::class => AiProductionProvenance::class] as $port => $unavailable) {
            $this->app->bind($port, fn ($app, array $parameters) => array_key_exists('context', $parameters)
                ? $this->aiRuns($parameters['context']) : new $unavailable);
        }
        $this->app->bind(CreditReservations::class, function (Application $app, array $parameters): CreditReservations {
            if (config('contentstudio.billing.enabled', false) === false) {
                return new CommerceCreditReservations;
            }

            return $this->billingReservations($app, $parameters['context'] ?? null);
        });
        $this->app->bind(CreditReservationRelease::class, function (Application $app, array $parameters): CreditReservationRelease {
            if (config('contentstudio.billing.enabled', false) === false) {
                return new CommerceCreditReservationRelease;
            }

            return $this->billingReservations($app, $parameters['context'] ?? null);
        });
        $this->app->bind(AnonymizedActors::class, IdentityAnonymizedActors::class);
        $this->app->bind(HeldPrescreenQueue::class, fn (): HeldPrescreenQueue => new HttpHeldPrescreenQueue($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(PublicationPrescreen::class, fn (): PublicationPrescreen => new HttpPublicationPrescreen($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(ClassDirectory::class, function (Application $app): ClassDirectory {
            $url = getenv('CONTENT_SCHOOL_URL');
            $secret = getenv('CONTENT_SCHOOL_CREDENTIAL');
            if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return new HttpClassDirectory(null, $app->make(TenantContext::class));
            }

            return new HttpClassDirectory(
                new WireClient(new ContractCatalog($this->wireContractsDir()),
                    new OwnerEndpoint('content', 'school', $url, $secret, ! $app->environment('production'))),
                $app->make(TenantContext::class),
            );
        });
        $this->app->bind(EventOutboxReader::class, OwnEventOutboxReader::class);
        $this->app->bind(MaterialOriginalCustodyPort::class, VaulterMaterialOriginalCustody::class);
        $this->app->bind(MaterialRightsAuthorityPort::class, AzguardMaterialRightsAuthority::class);
        $this->app->bindIf(ContentOriginalFilesBindingPort::class, UnavailableContentOriginalFilesBinding::class);
        if (config('contentstudio.knowkit_retrieval_enabled', filter_var(getenv('KNOWKIT_RETRIEVAL_ENABLED') ?: false, FILTER_VALIDATE_BOOL)) === true) {
            $this->app->scoped(DirectKnowKitRetrievalAdapter::class, static function (Application $app) {
                $disclosureClass = 'KnowKit\\Domain\\Layers\\DisclosureMode';
                if (! enum_exists($disclosureClass)) {
                    $root = getenv('KNOWKIT_ROOT') ?: base_path('../../.private/knowkit');
                    if (! is_string($root) || ! is_file($root.'/packages/core/src/Domain/Layers/DisclosureMode.php')) {
                        throw new LogicException('Summary retrieval requires KnowKit core.');
                    }
                    require_once $root.'/packages/core/src/Domain/Layers/ResolutionTier.php';
                    require_once $root.'/packages/core/src/Domain/Layers/DisclosureMode.php';
                }

                return new DirectKnowKitRetrievalAdapter(
                    enabled: true,
                    guard: $app->make(AtomicFormulaGraphemeGuard::class),
                );
            });
        }
        $this->app->bindIf(KnowKitBookExtractionPort::class, UnavailableKnowKitBookExtraction::class);
        $this->app->scoped(ContentStudioApplication\FilesBinding\BindContentOriginalToFiles::class, ContentStudioApplication\FilesBinding\BindContentOriginalToFiles::class);
        $this->app->scoped(ContentStudioApplication\KnowKit\ExtractAndReviewBookFragments::class, ContentStudioApplication\KnowKit\ExtractAndReviewBookFragments::class);
    }

    /** Persisted context is supplied with makeWith(CreditReservations::class, ['context' => $context]). */
    private function billingReservations(Application $app, mixed $context): HttpCreditReservations
    {
        if (! $app->environment('local', 'testing')) {
            throw new CapabilityUnavailable('content.billing.consumer', 'content', 'p410_acceptance_required');
        }
        ServiceCatalog::requireCapability('content.billing.consumer', 'content');
        if ((ServiceCatalog::read('capabilities.json')['capabilities']['content.billing.consumer']['owner'] ?? null) !== 'content') {
            throw new CapabilityUnavailable('content.billing.consumer', 'content', 'billing_approval_owner_mismatch');
        }
        $url = config('contentstudio.billing.url');
        $credential = config('contentstudio.billing.credential', []);
        $secret = is_array($credential) ? ($credential['secret'] ?? null) : null;
        if (config('contentstudio.billing.enabled') !== true || ! is_string($url)
            || filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || ! is_string($secret) || strlen(trim($secret)) < 32
            || ($credential['caller'] ?? null) !== 'content' || ($credential['owner'] ?? null) !== 'commerce'
            || ($credential['operations'] ?? null) !== ['commerce.reservations.reserve', 'commerce.reservations.release']) {
            throw new CapabilityUnavailable('content.billing.consumer', 'content', 'billing_configuration_incomplete');
        }
        if (! $context instanceof CallContext) {
            throw new CapabilityUnavailable('commerce.reservations.reserve', 'commerce', 'persisted_context_required');
        }

        return new HttpCreditReservations($app->make(WireClient::class, [
            'catalog' => new ContractCatalog($this->wireContractsDir()),
            'endpoint' => new OwnerEndpoint('content', 'commerce', $url, $secret, testing: true),
        ]), $app->make(TenantContext::class), $context);
    }

    /** wire client of the moderation owner (CONTENT_MODERATION_URL/_CREDENTIAL); an unset endpoint fails closed. */
    private function moderationClient(): WireClient
    {
        $secret = getenv('CONTENT_MODERATION_CREDENTIAL');
        $url = getenv('CONTENT_MODERATION_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('content.moderation', 'moderation', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(
            new ContractCatalog($this->wireContractsDir()),
            new OwnerEndpoint('content', 'moderation', $url, $secret, $testing),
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

    private function wireContractsDir(): string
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
