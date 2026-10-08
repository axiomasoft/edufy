<?php

namespace Journal;

use AiCore\Contracts\DictatedBehaviorNotePort;
use AiCore\Contracts\HomeworkIntegrityScan;
use Contingent\Contracts\GiaAdmission as GiaAdmissionPort;
use Contingent\Contracts\StudentAcademicRecordReader;
use Files\Contracts\AttachableRegistry;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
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
use Journal\Contracts\AiCheckPort;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\BehaviorWriter;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\DisputeResolver;
use Journal\Contracts\DisputeWriter;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\NotificationAudienceReader;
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
use Journal\Infrastructure\Dictation\DictatedBehaviorNoteWriter;
use Journal\Infrastructure\Erasure\JournalRetainHandler;
use Journal\Infrastructure\Lifecycle\JournalRowRetention;
use Journal\Infrastructure\Lifecycle\StatementRetentionPolicy;
use Journal\Infrastructure\Lifecycle\StatementWriteGuard;
use Journal\Policies\AuthorOrHomeroomDisputeResolver;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\StateMachinePort;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class JournalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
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
        $this->app->bind(abstract: NotificationAudienceReader::class, concrete: Infrastructure\NotificationAudienceReader::class);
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
        $bind(DB::connection());
        $this->app->make(DataLifecycleRegistry::class)->register(model: FinalizedStatement::class, policy: StatementRetentionPolicy::class);
        $this->app->make(DataLifecycleRegistry::class)->register(model: Mark::class, policy: JournalRowRetention::class);
        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'jrn_archive', handler: JournalRetainHandler::class, models: [FinalizedStatement::class, FinalizedStatementEntry::class, Mark::class, Attendance::class, AbsenceEpisode::class, AttendanceEpisodeEffect::class, BehaviorNote::class, MarkDispute::class, Submission::class, Assignment::class, ClassSession::class, AcademicDebt::class, AcademicDebtAttempt::class, GiaAdmission::class, GiaResult::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        $attachments = $this->app->make(AttachableRegistry::class);
        $statementPolicy = $this->app->make(StatementAttachmentPolicy::class);
        $attachments->register(attachableType: FinalizedStatement::class, visibility: $statementPolicy, archivePolicy: $statementPolicy);
        $attachments->register(attachableType: Submission::class, visibility: $this->app->make(JournalAttachmentVisibility::class), archivePolicy: $this->app->make(SubmissionAttachmentArchivePolicy::class));
        $attachments->register(attachableType: AbsenceEpisode::class, visibility: $this->app->make(JournalAttachmentVisibility::class));

        $machine = $this->app->make(SubmissionMachine::class);
        $this->app->make(StateMachinePort::class)->register(
            subjectType: 'submission',
            modelClass: $machine->model(),
            edges: $machine->transitions(resolve: fn (): SubmissionMachine => $this->app->make(SubmissionMachine::class)),
        );
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
