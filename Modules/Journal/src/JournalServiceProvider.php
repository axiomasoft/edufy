<?php

namespace Journal;

use Contingent\Contracts\GiaAdmission as GiaAdmissionPort;
use Contingent\Contracts\StudentAcademicRecordReader;
use Files\Contracts\AttachableRegistry;
use Illuminate\Support\ServiceProvider;
use Journal\Application\Attendance\JournalAttachmentVisibility;
use Journal\Application\Attendance\MarkAttendanceAction;
use Journal\Application\Disputes\MarkDisputeWriter;
use Journal\Application\Finalization\FinalizeTermAction;
use Journal\Application\Homework\CancelAiCheckForSubmissionAction;
use Journal\Application\Homework\ConfirmAiCheckAction;
use Journal\Application\Homework\IssueAssignmentAction;
use Journal\Application\Homework\RejectAiCheckAction;
use Journal\Application\Homework\RequestAiCheckAction;
use Journal\Application\Homework\SubmissionAttachmentArchivePolicy;
use Journal\Application\Homework\SubmitAction;
use Journal\Application\Lesson\ConductLessonAction;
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
use Journal\Contracts\SchoolJournalAnalyticsReader;
use Journal\Contracts\StudentLessonReader;
use Journal\Contracts\SubmissionWriter;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\AcademicDebtAttempt;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Journal\Domain\Models\BehaviorNote;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\MarkDispute;
use Journal\Domain\Models\Submission;
use Journal\Domain\StateMachines\SubmissionMachine;
use Journal\Infrastructure\Ai\AiCheckPortAdapter;
use Journal\Infrastructure\Erasure\JournalRetainHandler;
use Journal\Policies\AuthorOrHomeroomDisputeResolver;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\StateMachinePort;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class JournalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: AssignmentWriter::class, concrete: IssueAssignmentAction::class);
        $this->app->bind(abstract: AiCheckPort::class, concrete: AiCheckPortAdapter::class);
        $this->app->bind(abstract: SubmissionWriter::class, concrete: SubmitAction::class);
        $this->app->bind(abstract: RequestAiCheckAction::class, concrete: RequestAiCheckAction::class);
        $this->app->bind(abstract: ConfirmAiCheckAction::class, concrete: ConfirmAiCheckAction::class);
        $this->app->bind(abstract: RejectAiCheckAction::class, concrete: RejectAiCheckAction::class);
        $this->app->bind(abstract: CancelAiCheckForSubmissionAction::class, concrete: CancelAiCheckForSubmissionAction::class);
        $this->app->bind(abstract: AttendanceWriter::class, concrete: MarkAttendanceAction::class);
        $this->app->bind(abstract: ClassSessionWriter::class, concrete: ConductLessonAction::class);
        $this->app->bind(abstract: MarkWriter::class, concrete: CurrentMarkWriter::class);
        $this->app->bind(abstract: BehaviorWriter::class, concrete: BehaviorNoteWriter::class);
        $this->app->bind(abstract: DisputeWriter::class, concrete: MarkDisputeWriter::class);
        $this->app->bind(abstract: DisputeResolver::class, concrete: AuthorOrHomeroomDisputeResolver::class);
        $this->app->bind(abstract: ParentVisibility::class, concrete: ParentVisibilityPolicy::class);
        $this->app->bind(abstract: SchoolJournalAnalyticsReader::class, concrete: Infrastructure\SchoolJournalAnalyticsEloquentReader::class);
        $this->app->bind(abstract: ParentDigestReader::class, concrete: Infrastructure\ParentDigestEloquentReader::class);
        $this->app->bind(abstract: NotificationAudienceReader::class, concrete: Infrastructure\NotificationAudienceReader::class);
        $this->app->bind(abstract: TermMarkFinalizer::class, concrete: FinalizeTermAction::class);
        $this->app->bind(abstract: GiaAdmissionPort::class, concrete: Infrastructure\Contingent\JournalGiaAdmission::class);
        $this->app->bind(abstract: StudentAcademicRecordReader::class, concrete: Infrastructure\Contingent\JournalStudentAcademicRecordReader::class);
        $this->app->bind(abstract: \Timetable\Contracts\ClassSessionWriter::class, concrete: Infrastructure\Timetable\ClassSessionWriter::class);
        $this->app->scoped(abstract: StudentLessonReader::class, concrete: Infrastructure\StudentLessonReader::class);
    }

    public function boot(): void
    {
        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'jrn_archive', handler: JournalRetainHandler::class, models: [Mark::class, Attendance::class, AbsenceEpisode::class, AttendanceEpisodeEffect::class, BehaviorNote::class, MarkDispute::class, Submission::class, Assignment::class, ClassSession::class, AcademicDebt::class, AcademicDebtAttempt::class, GiaAdmission::class, GiaResult::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        $attachments = $this->app->make(AttachableRegistry::class);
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
