<?php

namespace Journal;

use Contingent\Contracts\GiaAdmission as GiaAdmissionPort;
use Contingent\Contracts\StudentAcademicRecordReader;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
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
use Journal\Application\Lesson\ConductLesson;
use Journal\Application\Marks\BehaviorNoteWriter;
use Journal\Application\Marks\CurrentMarkWriter;
use Journal\Application\Marks\ParentVisibilityPolicy;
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
use Journal\Application\Ports\Identity\SchoolMembershipReader;
use Journal\Application\Ports\Notifications\CategoryRegistry;
use Journal\Application\Ports\Platform\DataLifecycleRegistry;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\AiCheckPort;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\BehaviorWriter;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\DisputeResolver;
use Journal\Contracts\DisputeWriter;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\ParentDigestReader;
use Journal\Contracts\ParentVisibility;
use Journal\Contracts\SchoolAttestationCountsReader;
use Journal\Contracts\SchoolJournalAnalyticsReader;
use Journal\Contracts\StudentLessonReader;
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
use Journal\Infrastructure\Clients\Files\HttpFilesArchiveAttachments;
use Journal\Infrastructure\Clients\Files\HttpFilesAttachFile;
use Journal\Infrastructure\Clients\Files\HttpFilesHasAttachment;
use Journal\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Journal\Infrastructure\Dictation\DictatedBehaviorNoteWriter;
use Journal\Infrastructure\Erasure\JournalRetainHandler;
use Journal\Infrastructure\Identity\CanonicalAccountReader;
use Journal\Infrastructure\Lifecycle\JournalRowRetention;
use Journal\Infrastructure\Lifecycle\SchoolDataLifecycleRegistry;
use Journal\Infrastructure\Lifecycle\StatementRetentionPolicy;
use Journal\Infrastructure\Lifecycle\StatementWriteGuard;
use Journal\Infrastructure\Unavailable\AiAgentRunCancellation;
use Journal\Infrastructure\Unavailable\AiAgentRunner;
use Journal\Infrastructure\Unavailable\AiAgentTaskReader;
use Journal\Infrastructure\Unavailable\AiTaskConfirmation;
use Journal\Infrastructure\Unavailable\IdentityCanonicalAccountResolver;
use Journal\Infrastructure\Unavailable\NotificationsCategoryRegistry;
use Journal\Infrastructure\Unavailable\PlatformSettingsPort;
use Journal\Policies\AuthorOrHomeroomDisputeResolver;
use Journal\Presentation\Internal\AttestationCountsWireHandlers;
use Journal\Presentation\Internal\IntervalsWireHandlers;
use Journal\Presentation\Internal\ParentVisibilityWireHandlers;
use Journal\Presentation\Internal\StudentLessonWireHandlers;
use Journal\Presentation\Internal\VisibilityWireHandlers;
use SchoolOrg\SchoolOrgServiceProvider;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class JournalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // C1.2: school.parent_visibility.* served by Journal on the school wire boundary (registry owned by SchoolOrg).
        $this->callAfterResolving(SchoolOrgServiceProvider::WIRE_HANDLERS, function (HandlerRegistry $handlers): void {
            $visibility = fn (): ParentVisibilityWireHandlers => $this->app->make(ParentVisibilityWireHandlers::class);
            $handlers->bind('school.parent_visibility.marks', fn (OperationRequest $r): HandlerResult => $visibility()->marks($r));
            $handlers->bind('school.parent_visibility.behavior', fn (OperationRequest $r): HandlerResult => $visibility()->behavior($r));
            $handlers->bind('school.student_lesson_reader.for_interval', fn (OperationRequest $r): HandlerResult => $this->app->make(StudentLessonWireHandlers::class)->forInterval($r));
            $handlers->bind('school.visibility.check', fn (OperationRequest $r): HandlerResult => $this->app->make(VisibilityWireHandlers::class)->check($r));
            $handlers->bind('school.intervals.check', fn (OperationRequest $r): HandlerResult => $this->app->make(IntervalsWireHandlers::class)->check($r));
            $handlers->bind('school.school_attestation_counts_reader.counts', fn (OperationRequest $r): HandlerResult => $this->app->make(AttestationCountsWireHandlers::class)->counts($r));
        });
        $this->registerUnavailableAdapters();
        $this->app->bind(SchoolAttestationCountsReader::class, Infrastructure\Government\SchoolAttestationCountsReader::class);
        $this->app->bind(abstract: AssignmentWriter::class, concrete: IssueAssignment::class);
        $this->app->bind(abstract: AiCheckPort::class, concrete: AiCheckPortAdapter::class);
        $this->app->bind(abstract: HomeworkIntegrityScan::class, concrete: HomeworkIntegrityScanAdapter::class);
        $this->app->bind(abstract: SubmissionWriter::class, concrete: Submit::class);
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
        $this->app->bind(abstract: SchoolJournalAnalyticsReader::class, concrete: Infrastructure\SchoolJournalAnalyticsEloquentReader::class);
        $this->app->bind(abstract: ParentDigestReader::class, concrete: Infrastructure\ParentDigestEloquentReader::class);
        $this->app->bind(abstract: TermMarkFinalizer::class, concrete: FinalizeTerm::class);
        $this->app->bind(abstract: GiaAdmissionPort::class, concrete: Infrastructure\Contingent\JournalGiaAdmission::class);
        $this->app->bind(abstract: StudentAcademicRecordReader::class, concrete: Infrastructure\Contingent\JournalStudentAcademicRecordReader::class);
        $this->app->bind(abstract: \Timetable\Contracts\ClassSessionWriter::class, concrete: Infrastructure\Timetable\ClassSessionWriter::class);
        $this->app->scoped(abstract: StudentLessonReader::class, concrete: Infrastructure\StudentLessonReader::class);
    }

    public function boot(): void
    {
        $bind = function (Connection $connection): void {
            $connection->beforeExecuting(fn (string $sql) => $this->app->make(StatementWriteGuard::class)->check($sql));
        };
        Event::listen(ConnectionEstablished::class, fn (ConnectionEstablished $event) => $bind($event->connection));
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
        $modulePath = dirname(__DIR__);

        // C1.1: the module's console commands and schedules belong to the school service (as Platform's do in its own).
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

    /** A2.5: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(AttachFile::class, fn (): AttachFile => new HttpFilesAttachFile($this->filesClient(), $this->filesContext()));
        $this->app->bind(HasAttachment::class, fn (): HasAttachment => new HttpFilesHasAttachment($this->filesClient(), $this->filesContext()));
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(SchoolMembershipReader::class, LocalSchoolMembershipReader::class);
        $this->app->bind(ArchiveAttachments::class, fn (): ArchiveAttachments => new HttpFilesArchiveAttachments($this->filesClient(), $this->filesContext()));
        $this->app->bind(AgentRunCancellation::class, AiAgentRunCancellation::class);
        $this->app->bind(AgentTaskReader::class, AiAgentTaskReader::class);
        $this->app->bind(TaskConfirmation::class, AiTaskConfirmation::class);
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->identityParentClient(), $this->identityParentContext()));
        $this->app->bind(AgentRunner::class, AiAgentRunner::class);
        $this->app->bind(CanonicalAccountResolver::class, IdentityCanonicalAccountResolver::class);
        $this->app->bind(DataLifecycleRegistry::class, SchoolDataLifecycleRegistry::class); // C1.1: school-local after B4.2
        $this->app->bind(CategoryRegistry::class, NotificationsCategoryRegistry::class);
        $this->app->bind(AccountReader::class, CanonicalAccountReader::class);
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

    /** C1.2: wire client of the identity owner (SCHOOL_IDENTITY_URL/_CREDENTIAL); an unset endpoint fails closed in production. */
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
