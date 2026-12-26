<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Providers;

use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Moderation\Application\HeldReview\HeldReviewDecisionService;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentTaskReader;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Ports\HeldReview\HeldReviewAuthorityPort;
use Moderation\Application\Ports\HeldReview\HeldReviewObjectObserverPort;
use Moderation\Application\Ports\HeldReview\HeldReviewPostApprovalRevokePort;
use Moderation\Application\Ports\Identity\ActorPrincipals;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Ports\Platform\DataLifecycleRegistry;
use Moderation\Application\Ports\Platform\SettingsPort;
use Moderation\Application\Ports\PrescreenPortAdapter;
use Moderation\Application\Ports\SanctionGateAdapter;
use Moderation\Application\Ports\School\PrescreenPort;
use Moderation\Application\Ports\School\SanctionGate;
use Moderation\Application\Ports\School\SchoolPermissionReader;
use Moderation\Application\Ports\School\SchoolStaffDirectory;
use Moderation\Application\Ports\School\TeachingSanctionReader;
use Moderation\Application\Ports\TeachingSanctionReaderAdapter;
use Moderation\Application\Prescreen\PrescreenAdapter;
use Moderation\Application\Processes\SchoolSanctionAdmission;
use Moderation\Application\Queue\ModerationQueueService;
use Moderation\Application\Queue\ResolveHeldContent;
use Moderation\Application\SocialSafety\QualifyModKitSocialSafety;
use Moderation\Contracts\ActiveComplaintReader;
use Moderation\Contracts\ModerationQueue;
use Moderation\Contracts\PrescreenGate;
use Moderation\Contracts\SchoolModerationAnalyticsReader;
use Moderation\Contracts\SchoolSanctionAdmissionPort;
use Moderation\Contracts\SocialSafety\ModKitSocialSafetyQualificationPort;
use Moderation\Domain\Fsm\AppealMachine;
use Moderation\Domain\Fsm\ComplaintMachine;
use Moderation\Domain\Fsm\SanctionMachine;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Domain\Models\WireCommand;
use Moderation\Infrastructure\Audit\LocalAuditReadFeed;
use Moderation\Infrastructure\Clients\Ai\HttpAgentRuns;
use Moderation\Infrastructure\Clients\Ai\HttpCrisisDetectionParser;
use Moderation\Infrastructure\Clients\Identity\HttpActorPrincipals;
use Moderation\Infrastructure\Clients\Identity\HttpPlatformModerationReader;
use Moderation\Infrastructure\Clients\Identity\HttpPrivacyReviewAuthority;
use Moderation\Infrastructure\Clients\Identity\IdentityPrincipals;
use Moderation\Infrastructure\Clients\School\HttpSchoolPermissionReader;
use Moderation\Infrastructure\Clients\School\HttpSchoolStaffDirectory;
use Moderation\Infrastructure\Composition\OwnerAdmission;
use Moderation\Infrastructure\Erasure\ModerationErasureHandler;
use Moderation\Infrastructure\Files\ReportAttachmentVisibility;
use Moderation\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use Moderation\Infrastructure\Lifecycle\ModerationRetentionHoldReader;
use Moderation\Infrastructure\SchoolModerationAnalyticsEloquentReader;
use Moderation\Infrastructure\Settings\PolicySnapshotSettings;
use Moderation\Infrastructure\Tenancy\ModerationTenantSqlExemption;
use Moderation\Infrastructure\Unavailable\AiAgentRunner;
use Moderation\Infrastructure\Unavailable\AiAgentTaskReader;
use Moderation\Infrastructure\Unavailable\AiCrisisDetectionParser;
use Moderation\Infrastructure\Unavailable\AiCrisisReporter;
use Moderation\Infrastructure\Unavailable\CommerceEntitlementPort;
use Moderation\Infrastructure\Unavailable\Domain\AzguardHeldReviewAuthority;
use Moderation\Infrastructure\Unavailable\Domain\OwnerHeldReviewObjectObserver;
use Moderation\Infrastructure\Unavailable\Domain\OwnerHeldReviewPostApprovalRevoke;
use Moderation\Infrastructure\Unavailable\Domain\UnavailableModKitSocialSafetyQualification;
use Moderation\Presentation\Console\ReconcileOrphansCommand;
use Moderation\Presentation\Internal\CaseStatusHandlers;
use Moderation\Presentation\Internal\ModerationHandlers;
use Moderation\Presentation\Internal\ModerationQueryScope;
use Moderation\Presentation\Internal\ModerationQueueHandlers;
use Moderation\Presentation\Internal\SanctionProjectionHandlers;
use Moderation\Presentation\Internal\SanctionsHandlers;

abstract class ModerationServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(SchoolSanctionAdmission::class);
        $this->app->bind(abstract: SchoolSanctionAdmissionPort::class, concrete: static fn ($app) => $app->make(SchoolSanctionAdmission::class));
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/wire.php', 'moderation.wire');
        $this->registerUnavailableAdapters();
        $this->registerWire();
        $this->app->bind(ActorPrincipals::class, fn (): ActorPrincipals => new HttpActorPrincipals($this->identityClient()));
        $this->app->bind(SchoolPermissionReader::class, fn (): SchoolPermissionReader => new HttpSchoolPermissionReader($this->schoolClient(), $this->app->make(TenantContext::class)));
        $this->app->bind(SchoolStaffDirectory::class, fn (): SchoolStaffDirectory => new HttpSchoolStaffDirectory($this->schoolClient(), $this->app->make(TenantContext::class)));
        // owner-local adapters (carriers) replace the former Platform consumer adapters.
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(AuditReadFeed::class, LocalAuditReadFeed::class);
        $this->app->scoped(abstract: PrescreenGate::class, concrete: PrescreenAdapter::class);
        $this->app->scoped(abstract: ModerationQueue::class, concrete: ModerationQueueService::class);
        $this->app->scoped(abstract: SanctionGate::class, concrete: SanctionGateAdapter::class);
        $this->app->scoped(abstract: PrescreenPort::class, concrete: PrescreenPortAdapter::class);
        $this->app->scoped(abstract: TeachingSanctionReader::class, concrete: TeachingSanctionReaderAdapter::class);
        $this->app->bind(abstract: SchoolModerationAnalyticsReader::class, concrete: SchoolModerationAnalyticsEloquentReader::class);
        $this->app->scoped(abstract: ActiveComplaintReader::class, concrete: ModerationRetentionHoldReader::class);
        $this->app->scoped(abstract: HeldReviewDecisionService::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new ModerationTenantSqlExemption);
        $this->app->make(TenantSqlCarrierPolicies::class)->nullableSchoolScope(static::class, 'mod_sanctions', 'mod_sanction_changes', 'mod_held_content', 'mod_reports', 'mod_prescreen_verdicts', 'mod_held_review_admissions', 'mod_held_review_decisions');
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

        $modulePath = dirname(__DIR__, 3);
        $this->loadRoutesFrom($modulePath.'/routes/sanctions.php');

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->commands(commands: [ReconcileOrphansCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('moderation:reconcile-orphans')->dailyAt('03:30')->withoutOverlapping();
        });

        $registry = $this->app->make(LifecycleRegistrar::class);
        $this->app->make(RetentionReaderRegistrar::class)->register(id: 'moderation.retention_hold', readerClass: ModerationRetentionHoldReader::class, factory: fn () => $this->app->make(ModerationRetentionHoldReader::class));
        $registry->registerErasure(
            contour: 'mod_host',
            handler: ModerationErasureHandler::class,
            models: [Report::class, Sanction::class, Appeal::class],
            retentionBasis: 'DP-08 §2.2: юридически значимая история модерации удерживается до истечения срока.',
        );
    }

    private function aiRuns(mixed $context): HttpAgentRuns
    {
        if (! $context instanceof CallContext) {
            throw new CapabilityUnavailable('moderation.ai', 'ai', 'wire:forbidden:not_applied');
        }
        $tenant = $this->app->make(TenantContext::class);
        $key = $tenant->key();
        if ($key->type !== 'school' || ($context->scope['type'] ?? null) !== 'school'
            || ($context->scope['owner'] ?? null) !== 'ai' || ($context->scope['id'] ?? null) !== $key->id
            || ! in_array($context->scope['purpose'] ?? null, ['runs.request', 'runs.read'], true)
            || $context->actorCredential === null || trim($context->actorCredential) === '') {
            throw new CapabilityUnavailable('moderation.ai', 'ai', 'wire:forbidden:not_applied');
        }
        $url = getenv('MODERATION_AI_URL');
        $secret = getenv('MODERATION_AI_CREDENTIAL');
        if (! is_string($url) || trim($url) === '' || ! is_string($secret) || strlen(trim($secret)) < 32) {
            throw new CapabilityUnavailable('moderation.ai', 'ai', 'wire:unavailable:not_applied');
        }

        return new HttpAgentRuns(new WireClient(new ContractCatalog($this->contractsDir()),
            new OwnerEndpoint('moderation', 'ai', $url, $secret, ! $this->app->environment('production'))), $tenant, $context);
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        // An explicit caller-owned context selects consolidated IO without cutting over native orchestration.
        foreach ([AgentRunner::class => AiAgentRunner::class, AgentTaskReader::class => AiAgentTaskReader::class] as $port => $unavailable) {
            $this->app->bind($port, fn ($app, array $parameters) => array_key_exists('context', $parameters)
                ? $this->aiRuns($parameters['context']) : new $unavailable);
        }
        $this->app->bind(CrisisDetectionParser::class, function ($app): CrisisDetectionParser {
            $url = getenv('MODERATION_AI_URL');
            $secret = getenv('MODERATION_AI_CREDENTIAL');
            if (! is_string($url) || trim($url) === '' || ! is_string($secret) || strlen(trim($secret)) < 32) {
                return new AiCrisisDetectionParser;
            }

            return new HttpCrisisDetectionParser(new WireClient(new ContractCatalog($this->contractsDir()),
                new OwnerEndpoint('moderation', 'ai', $url, $secret, ! $app->environment('production'))),
                $app->make(TenantContext::class));
        });
        $this->app->bind(CrisisReporter::class, AiCrisisReporter::class);
        $this->app->bind(EntitlementPort::class, CommerceEntitlementPort::class);
        $this->app->bind(PrivacyReviewAuthority::class, HttpPrivacyReviewAuthority::class);
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bind(PlatformModerationReader::class, HttpPlatformModerationReader::class);
        $this->app->scoped(IdentityPrincipals::class, fn (): IdentityPrincipals => new IdentityPrincipals($this->identityClient()));
        $this->app->bind(HeldReviewAuthorityPort::class, AzguardHeldReviewAuthority::class);
        $this->app->bind(HeldReviewObjectObserverPort::class, OwnerHeldReviewObjectObserver::class);
        $this->app->bind(HeldReviewPostApprovalRevokePort::class, OwnerHeldReviewPostApprovalRevoke::class);
        $this->app->bindIf(ModKitSocialSafetyQualificationPort::class, UnavailableModKitSocialSafetyQualification::class);
        $this->app->scoped(QualifyModKitSocialSafety::class, QualifyModKitSocialSafety::class);
    }

    /** the moderation owner boundary (contracts/moderation/http/v1); one handler per operation. */
    private function registerWire(): void
    {
        $this->app->singleton(ModerationHandlers::class);
        $this->app->scoped(ModerationQueueHandlers::class, fn (): ModerationQueueHandlers => new ModerationQueueHandlers(
            $this->app->make(ModerationQueryScope::class),
            $this->identityClient(),
            $this->app->make(SchoolPermissionReader::class),
            $this->app->make(ResolveHeldContent::class),
        ));
        $this->app->singleton(IdempotencyRegistry::class, fn () => new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: (new WireCommand)->getTable(), owner: 'moderation',
        ));
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = new ContractCatalog($this->contractsDir());
            $entries = config('moderation.wire.credentials');
            $handlers = new HandlerRegistry($catalog, 'moderation');
            $handler = $this->app->make(ModerationHandlers::class);
            $authorize = fn (OperationRequest $r): string => $handler->authorizeCommand($r);
            $prepare = fn (OperationRequest $r, string $hash, string $binding) => $handler->prepareCommand($r, $hash, $binding);
            $revalidate = fn (OperationRequest $r): string => $handler->revalidateCommand($r);
            $handlers->bind('moderation.case_status.read', fn (OperationRequest $r): HandlerResult => $this->app->make(CaseStatusHandlers::class)->read($r));
            $handlers->bind('moderation.sanctions.check', fn (OperationRequest $r): HandlerResult => $this->app->make(SanctionsHandlers::class)->check($r));
            foreach (['snapshot', 'platform_snapshot'] as $operation) {
                $handlers->bind('moderation.sanctions.'.$operation, fn (OperationRequest $r): HandlerResult => $this->app->make(SanctionProjectionHandlers::class)->snapshot($r));
            }
            foreach (['changes', 'platform_changes'] as $operation) {
                $handlers->bind('moderation.sanctions.'.$operation, fn (OperationRequest $r): HandlerResult => $this->app->make(SanctionProjectionHandlers::class)->changes($r));
            }
            $handlers->bind('moderation.prescreen.request', fn (OperationRequest $r): HandlerResult => $handler->prescreenRequest($r), $authorize, $prepare, $revalidate);
            $queue = fn (): ModerationQueueHandlers => $this->app->make(ModerationQueueHandlers::class);
            $handlers->bind('moderation.queue.list', fn (OperationRequest $r): HandlerResult => $queue()->list($r));
            $handlers->bind('moderation.queue.resolve', fn (OperationRequest $r): HandlerResult => $queue()->resolve($r),
                fn (OperationRequest $r): string => $queue()->authorize($r));
            $handlers->bind('moderation.prescreen.status', fn (OperationRequest $r): HandlerResult => $this->app->make(ModerationHandlers::class)->prescreenStatus($r));
            $handlers->bind('moderation.verdicts.revoke', fn (OperationRequest $r): HandlerResult => $handler->verdictRevoke($r), $authorize, $prepare, $revalidate);
            $handlers->bind('moderation.prescreen_gate.resolve_held', fn (OperationRequest $r): HandlerResult => $this->app->make(ModerationHandlers::class)->resolveHeld($r));
            $handlers->bind('moderation.held_prescreen_queue.enqueue', fn (OperationRequest $r): HandlerResult => $handler->enqueueHeld($r), $authorize, $prepare, $revalidate);
            $handlers->bind('moderation.held_message_reports.open', fn (OperationRequest $r): HandlerResult => $handler->openHeldMessageReport($r), $authorize, $prepare, $revalidate);
            $handlers->bind('moderation.reports.submit', fn (OperationRequest $r): HandlerResult => $handler->submitReport($r), $authorize, $prepare, $revalidate);

            return new WireKernel(
                catalog: $catalog,
                owner: 'moderation',
                credentials: new CredentialStore('moderation', is_array($entries) ? $entries : [], $this->app->environment('production')),
                handlers: $handlers,
                registry: $this->app->make(IdempotencyRegistry::class),
            );
        });
    }

    /** Identity resolves actor credentials (identity.principals.validate); an unset endpoint fails closed. */
    private function identityClient(): WireClient
    {
        $secret = getenv('MODERATION_IDENTITY_CREDENTIAL');
        $url = getenv('MODERATION_IDENTITY_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('moderation.identity.principals.validate', 'identity', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('m', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('moderation', 'identity', $url, $secret, $testing));
    }

    private function schoolClient(): WireClient
    {
        $secret = getenv('MODERATION_SCHOOL_CREDENTIAL');
        $url = getenv('MODERATION_SCHOOL_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            throw new CapabilityUnavailable('moderation.school', 'school', 'wire:unavailable:not_applied');
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('moderation', 'school', $url, $secret, $testing));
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

        return dirname(__DIR__, 6).'/contracts';
    }
}
