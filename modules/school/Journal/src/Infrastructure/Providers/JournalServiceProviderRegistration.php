<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Providers;

use Contingent\Contracts\GiaAdmission as GiaAdmissionPort;
use Contingent\Contracts\StudentAcademicRecordReader;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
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
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Journal\Application\Attendance\JournalAttachmentVisibility;
use Journal\Application\Attendance\MarkAttendance;
use Journal\Application\Disputes\MarkDisputeWriter;
use Journal\Application\Finalization\FinalizeTerm;
use Journal\Application\Finalization\StatementAttachmentPolicy;
use Journal\Application\Homework\CancelAiCheckForSubmission;
use Journal\Application\Homework\ConfirmAiCheck;
use Journal\Application\Homework\HomeworkAiCheckObserver;
use Journal\Application\Homework\IssueAssignment;
use Journal\Application\Homework\RejectAiCheck;
use Journal\Application\Homework\RequestAiCheck;
use Journal\Application\Homework\ResolveSubmissionTerm;
use Journal\Application\Homework\SubmissionAttachmentArchivePolicy;
use Journal\Application\Homework\Submit;
use Journal\Application\HomeworkDecision\ApplyHomeworkArchiveIntent;
use Journal\Application\HomeworkDecision\HomeworkTeacherDecisionService;
use Journal\Application\HomeworkDecision\PersistHomeworkDecisionEffect;
use Journal\Application\Lesson\ConductLesson;
use Journal\Application\Marks\BehaviorNoteWriter;
use Journal\Application\Marks\CurrentMarkWriter;
use Journal\Application\Marks\ParentVisibilityPolicy;
use Journal\Application\Policies\AuthorOrHomeroomDisputeResolver;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Ai\AgentRunCancellation;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\DictatedBehaviorNotePort;
use Journal\Application\Ports\Ai\HomeworkIntegrityScan;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Application\Ports\Files\AttachFile;
use Journal\Application\Ports\Files\HasAttachment;
use Journal\Application\Ports\Identity\AccountReader;
use Journal\Application\Ports\Identity\CanonicalAccountResolver;
use Journal\Application\Ports\Identity\ParentRelationshipReader;
use Journal\Application\Ports\Platform\DataLifecycleRegistry;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Application\Ports\School\SchoolMembershipReader;
use Journal\Contracts\AiCheckPort;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\BehaviorWriter;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\DisputeResolver;
use Journal\Contracts\DisputeWriter;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionPort;
use Journal\Contracts\JournalReportingCaptureChangesReader;
use Journal\Contracts\JournalSourceCheckpoints;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\ParentDigestReader;
use Journal\Contracts\ParentVisibility;
use Journal\Contracts\SchoolAttestationCountsReader;
use Journal\Contracts\SchoolJournalAnalyticsReader;
use Journal\Contracts\StudentLessonReader;
use Journal\Contracts\SubmissionPolicyPort;
use Journal\Contracts\SubmissionWriter;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Fsm\SubmissionMachine;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\AcademicDebtAttempt;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Journal\Domain\Models\BehaviorNote;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\FinalizedStatement;
use Journal\Domain\Models\FinalizedStatementEntry;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\MarkDispute;
use Journal\Domain\Models\Submission;
use Journal\Infrastructure\Ai\AiCheckPortAdapter;
use Journal\Infrastructure\Ai\HomeworkIntegrityScanAdapter;
use Journal\Infrastructure\Authorization\LocalSchoolMembershipReader;
use Journal\Infrastructure\Clients\Ai\HttpAgentRuns;
use Journal\Infrastructure\Clients\Files\HttpFilesArchiveAttachments;
use Journal\Infrastructure\Clients\Files\HttpFilesAttachFile;
use Journal\Infrastructure\Clients\Files\HttpFilesHasAttachment;
use Journal\Infrastructure\Clients\Identity\HttpCanonicalAccountResolver;
use Journal\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Journal\Infrastructure\Clients\Identity\IdentityPrincipals;
use Journal\Infrastructure\Contingent\JournalGiaAdmission;
use Journal\Infrastructure\Contingent\JournalStudentAcademicRecordReader;
use Journal\Infrastructure\Dictation\DictatedBehaviorNoteWriter;
use Journal\Infrastructure\Erasure\JournalRetainHandler;
use Journal\Infrastructure\Identity\CanonicalAccountReader;
use Journal\Infrastructure\Lifecycle\JournalRowRetention;
use Journal\Infrastructure\Lifecycle\SchoolDataLifecycleRegistry;
use Journal\Infrastructure\Lifecycle\StatementRetentionPolicy;
use Journal\Infrastructure\Lifecycle\StatementWriteGuard;
use Journal\Infrastructure\ParentDigestEloquentReader;
use Journal\Infrastructure\Reporting\ClassTermAttendanceOpportunitiesEloquentReader;
use Journal\Infrastructure\Reporting\ClassTermSessionInventoryEloquentReader;
use Journal\Infrastructure\Reporting\JournalAttendanceMaterializationClosureEloquentReader;
use Journal\Infrastructure\Reporting\JournalCaptureLock;
use Journal\Infrastructure\Reporting\JournalReportingCaptureChangesEloquentReader;
use Journal\Infrastructure\SchoolJournalAnalyticsEloquentReader;
use Journal\Infrastructure\Settings\PolicySnapshotSettings;
use Journal\Infrastructure\Unavailable\AiAgentRunCancellation;
use Journal\Infrastructure\Unavailable\AiAgentRunner;
use Journal\Infrastructure\Unavailable\AiAgentTaskReader;
use Journal\Infrastructure\Unavailable\AiTaskConfirmation;
use Journal\Infrastructure\Unavailable\Domain\UnavailableHomeworkTeacherDecision;
use Journal\Presentation\Internal\ParentVisibilityWireHandlers;
use Journal\Presentation\Internal\VisibilityWireHandlers;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunitiesReader;
use SchoolOrg\Contracts\ClassTermSessionInventoryReader;
use SchoolOrg\Contracts\JournalAttendanceMaterializationClosureReader;
use SchoolOrg\Contracts\SchoolWireHandlers;
use SchoolOrg\Contracts\VisibilityDispatcherPort;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class JournalServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        // school.parent_visibility.* served by Journal on the school wire boundary (registry owned by SchoolOrg).
        $this->callAfterResolving(SchoolWireHandlers::BINDING, function (HandlerRegistry $handlers): void {
            $visibility = fn (): ParentVisibilityWireHandlers => $this->app->make(ParentVisibilityWireHandlers::class);
            $handlers->bind('school.parent_visibility.check', fn (OperationRequest $r): HandlerResult => $visibility()->check($r));
        });
        // school.visibility.check is one operation owned by SchoolOrg; Journal resolves the submission object type.
        $this->callAfterResolving(VisibilityDispatcherPort::class, function (VisibilityDispatcherPort $dispatcher): void {
            $dispatcher->register('submission', fn (OperationRequest $r): HandlerResult => $this->app->make(VisibilityWireHandlers::class)->check($r));
        });
        $this->registerUnavailableAdapters();
        $this->app->bind(ClassTermSessionInventoryReader::class, ClassTermSessionInventoryEloquentReader::class);
        $this->app->bind(JournalAttendanceMaterializationClosureReader::class, JournalAttendanceMaterializationClosureEloquentReader::class);
        $this->app->bind(ClassTermAttendanceOpportunitiesReader::class, ClassTermAttendanceOpportunitiesEloquentReader::class);
        $this->app->bind(JournalSourceCheckpoints::class, \Journal\Infrastructure\Reporting\JournalSourceCheckpoints::class);
        $this->app->bind(JournalReportingCaptureChangesReader::class, JournalReportingCaptureChangesEloquentReader::class);
        $this->app->bind(SchoolAttestationCountsReader::class, \Journal\Infrastructure\Government\SchoolAttestationCountsReader::class);
        $this->app->bind(abstract: AssignmentWriter::class, concrete: IssueAssignment::class);
        $this->app->bind(abstract: AiCheckPort::class, concrete: AiCheckPortAdapter::class);
        $this->app->bind(abstract: HomeworkIntegrityScan::class, concrete: HomeworkIntegrityScanAdapter::class);
        $this->app->bind(abstract: SubmissionWriter::class, concrete: Submit::class);
        $this->app->bind(abstract: SubmissionPolicyPort::class, concrete: JournalPolicy::class);
        $this->app->bind(abstract: RequestAiCheck::class, concrete: RequestAiCheck::class);
        $this->app->bind(abstract: ConfirmAiCheck::class, concrete: ConfirmAiCheck::class);
        $this->app->bind(abstract: RejectAiCheck::class, concrete: RejectAiCheck::class);
        $this->app->scoped(abstract: ResolveSubmissionTerm::class, concrete: ResolveSubmissionTerm::class);
        $this->app->scoped(abstract: HomeworkAiCheckObserver::class, concrete: HomeworkAiCheckObserver::class);
        $this->app->bind(abstract: CancelAiCheckForSubmission::class, concrete: CancelAiCheckForSubmission::class);
        $this->app->bind(abstract: AttendanceWriter::class, concrete: MarkAttendance::class);
        $this->app->bind(abstract: ClassSessionWriter::class, concrete: ConductLesson::class);
        $this->app->bind(abstract: MarkWriter::class, concrete: CurrentMarkWriter::class);
        $this->app->bind(abstract: BehaviorWriter::class, concrete: BehaviorNoteWriter::class);
        $this->app->bind(abstract: DictatedBehaviorNotePort::class, concrete: DictatedBehaviorNoteWriter::class);
        $this->app->bind(abstract: DisputeWriter::class, concrete: MarkDisputeWriter::class);
        $this->app->bind(abstract: DisputeResolver::class, concrete: AuthorOrHomeroomDisputeResolver::class);
        $this->app->bind(abstract: ParentVisibility::class, concrete: ParentVisibilityPolicy::class);
        $this->app->bind(abstract: SchoolJournalAnalyticsReader::class, concrete: SchoolJournalAnalyticsEloquentReader::class);
        $this->app->bind(abstract: ParentDigestReader::class, concrete: ParentDigestEloquentReader::class);
        $this->app->bind(abstract: TermMarkFinalizer::class, concrete: FinalizeTerm::class);
        $this->app->bind(abstract: GiaAdmissionPort::class, concrete: JournalGiaAdmission::class);
        $this->app->bind(abstract: StudentAcademicRecordReader::class, concrete: JournalStudentAcademicRecordReader::class);
        $this->app->bind(abstract: \Timetable\Contracts\ClassSessionWriter::class, concrete: \Journal\Infrastructure\Timetable\ClassSessionWriter::class);
        $this->app->scoped(abstract: StudentLessonReader::class, concrete: \Journal\Infrastructure\StudentLessonReader::class);
        $this->app->bindIf(HomeworkTeacherDecisionPort::class, UnavailableHomeworkTeacherDecision::class);
        $this->app->bind(ApplyHomeworkArchiveIntent::class);
        $this->app->bind(PersistHomeworkDecisionEffect::class);
        $this->app->scoped(HomeworkTeacherDecisionService::class, HomeworkTeacherDecisionService::class);
    }

    public function boot(): void
    {
        $owners = $this->app->make(TenantSqlWriteOwnerRegistry::class);
        $owners->register(PersistHomeworkDecisionEffect::class, 'persist');
        $owners->register(ApplyHomeworkArchiveIntent::class, 'processOne', 'sweepSchool');

        $bind = function (Connection $connection): void {
            $connection->beforeExecuting(fn (string $sql, array $bindings, Connection $executing) => $this->app->make(JournalCaptureLock::class)->check($sql, $bindings, $executing));
            $connection->beforeExecuting(fn (string $sql) => $this->app->make(StatementWriteGuard::class)->check($sql));
        };
        Event::listen(ConnectionEstablished::class, fn (ConnectionEstablished $event) => $bind($event->connection));
        foreach ($this->app->make('db')->getConnections() as $connection) {
            $bind($connection);
        }
        $this->app->make(LifecycleRegistrar::class)->register(model: FinalizedStatement::class, policy: StatementRetentionPolicy::class);
        $this->app->make(LifecycleRegistrar::class)->register(model: Mark::class, policy: JournalRowRetention::class);
        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'jrn_archive', handler: JournalRetainHandler::class, models: [FinalizedStatement::class, FinalizedStatementEntry::class, Mark::class, Attendance::class, AbsenceEpisode::class, AttendanceEpisodeEffect::class, BehaviorNote::class, MarkDispute::class, Submission::class, Assignment::class, ClassSession::class, AcademicDebt::class, AcademicDebtAttempt::class, GiaAdmission::class, GiaResult::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        $attachments = $this->app->make(AttachmentRegistrar::class);
        $statementPolicy = function () {
            ServiceCatalog::requireCapability('school.files.attachments');

            return $this->app->make(StatementAttachmentPolicy::class);
        };
        $attachments->register(attachableType: FinalizedStatement::class, visibility: $statementPolicy, archivePolicy: $statementPolicy);
        $visibility = function () {
            ServiceCatalog::requireCapability('school.files.attachments');

            return $this->app->make(JournalAttachmentVisibility::class);
        };
        $archive = function () {
            ServiceCatalog::requireCapability('school.files.attachments');

            return $this->app->make(SubmissionAttachmentArchivePolicy::class);
        };
        $attachments->register(attachableType: Submission::class, visibility: $visibility, archivePolicy: $archive);
        $attachments->register(attachableType: AbsenceEpisode::class, visibility: $visibility);

        $machine = $this->app->make(SubmissionMachine::class);
        $this->app->make(StateMachineRegistrar::class)->register(
            subjectType: 'submission',
            modelClass: $machine->model(),
            edges: $machine->transitions(resolve: fn (): SubmissionMachine => $this->app->make(SubmissionMachine::class)),
        );
        $modulePath = dirname(__DIR__, 3);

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
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(AttachFile::class, fn (): AttachFile => new HttpFilesAttachFile($this->filesClient(), $this->filesContext()));
        $this->app->bind(HasAttachment::class, fn (): HasAttachment => new HttpFilesHasAttachment($this->filesClient(), $this->filesContext()));
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(SchoolMembershipReader::class, LocalSchoolMembershipReader::class);
        $this->app->bind(ArchiveAttachments::class, fn (): ArchiveAttachments => new HttpFilesArchiveAttachments($this->filesClient(), $this->filesContext()));
        // Only an explicit, caller-owned context opts into consolidated AI IO. Homework now persists its intent
        // outside network IO, but school X-Actor-Credential tokens cannot authenticate to the AI audience.
        // Identity exchange requires its own login session; await a request-bound AI credential/delegation port.
        // Never derive credentials from actor IDs or retain bearer tokens in the durable homework intent.
        foreach ([AgentRunCancellation::class => AiAgentRunCancellation::class,
            AgentTaskReader::class => AiAgentTaskReader::class, TaskConfirmation::class => AiTaskConfirmation::class,
            AgentRunner::class => AiAgentRunner::class] as $port => $unavailable) {
            $this->app->bind($port, fn ($app, array $parameters) => array_key_exists('context', $parameters)
                ? $this->aiRuns($parameters['context']) : new $unavailable);
        }
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->identityParentClient(), $this->identityParentContext()));
        $this->app->bind(CanonicalAccountResolver::class, HttpCanonicalAccountResolver::class);
        $this->app->scoped(IdentityPrincipals::class, fn (): IdentityPrincipals => new IdentityPrincipals($this->identityParentClient()));
        $this->app->bind(DataLifecycleRegistry::class, SchoolDataLifecycleRegistry::class); // C1.1: school-local after B4.2
        $this->app->bind(AccountReader::class, CanonicalAccountReader::class);
    }

    private function aiRuns(mixed $context): HttpAgentRuns
    {
        if (! $context instanceof CallContext) {
            throw new CapabilityUnavailable('school.ai', 'ai', 'wire:forbidden:not_applied');
        }
        $tenant = $this->app->make(TenantContext::class);
        $key = $tenant->key();
        if ($key->type !== 'school' || ($context->scope['type'] ?? null) !== 'school'
            || ($context->scope['owner'] ?? null) !== 'ai' || ($context->scope['id'] ?? null) !== $key->id
            || ! in_array($context->scope['purpose'] ?? null, ['runs.request', 'runs.read', 'runs.decide'], true)
            || $context->actorCredential === null || trim($context->actorCredential) === '') {
            throw new CapabilityUnavailable('school.ai', 'ai', 'wire:forbidden:not_applied');
        }
        $url = getenv('SCHOOL_AI_URL');
        $secret = getenv('SCHOOL_AI_CREDENTIAL');
        if (! is_string($url) || trim($url) === '' || ! is_string($secret) || strlen(trim($secret)) < 32) {
            throw new CapabilityUnavailable('school.ai', 'ai', 'wire:unavailable:not_applied');
        }

        return new HttpAgentRuns(new WireClient(new ContractCatalog($this->contractsDir()),
            new OwnerEndpoint('school', 'ai', $url, $secret, ! $this->app->environment('production'))), $context, $tenant);
    }

    private function filesClient(): WireClient
    {
        $secret = getenv('SCHOOL_FILES_CREDENTIAL');
        $url = getenv('SCHOOL_FILES_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('school.files', 'files', 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint('school', 'files', $url, $secret, $testing));
    }

    /** @return \Closure(string): CallContext */
    private function filesContext(): \Closure
    {
        return fn (string $purpose): CallContext => new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => 'school', 'owner' => 'files', 'id' => null, 'purpose' => $purpose],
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

        return dirname(__DIR__, 6).'/contracts';
    }
}
