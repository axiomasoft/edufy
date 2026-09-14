<?php

namespace Journal;

use Files\Contracts\AttachableRegistry;
use Illuminate\Support\ServiceProvider;
use Journal\Application\Attendance\JournalAttachmentVisibility;
use Journal\Application\Attendance\MarkAttendanceAction;
use Journal\Application\Disputes\MarkDisputeWriter;
use Journal\Application\Finalization\FinalizeTermAction;
use Journal\Application\Lesson\ConductLessonAction;
use Journal\Application\Marks\BehaviorNoteWriter;
use Journal\Application\Marks\CurrentMarkWriter;
use Journal\Application\Marks\ParentVisibilityPolicy;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\BehaviorWriter;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\DisputeResolver;
use Journal\Contracts\DisputeWriter;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\ParentVisibility;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\Submission;
use Journal\Policies\AuthorOrHomeroomDisputeResolver;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class JournalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: AttendanceWriter::class, concrete: MarkAttendanceAction::class);
        $this->app->bind(abstract: ClassSessionWriter::class, concrete: ConductLessonAction::class);
        $this->app->bind(abstract: MarkWriter::class, concrete: CurrentMarkWriter::class);
        $this->app->bind(abstract: BehaviorWriter::class, concrete: BehaviorNoteWriter::class);
        $this->app->bind(abstract: DisputeWriter::class, concrete: MarkDisputeWriter::class);
        $this->app->bind(abstract: DisputeResolver::class, concrete: AuthorOrHomeroomDisputeResolver::class);
        $this->app->bind(abstract: ParentVisibility::class, concrete: ParentVisibilityPolicy::class);
        $this->app->bind(abstract: TermMarkFinalizer::class, concrete: FinalizeTermAction::class);
        $this->app->bind(abstract: \Timetable\Contracts\ClassSessionWriter::class, concrete: Infrastructure\Timetable\ClassSessionWriter::class);
    }

    public function boot(): void
    {
        $this->app->make(\Platform\Contracts\DataLifecycleRegistry::class)->registerErasure(contour: 'jrn_archive', handler: \Journal\Infrastructure\Erasure\JournalRetainHandler::class, models: [\Journal\Domain\Models\Mark::class, \Journal\Domain\Models\Attendance::class, \Journal\Domain\Models\AbsenceEpisode::class, \Journal\Domain\Models\AttendanceEpisodeEffect::class, \Journal\Domain\Models\BehaviorNote::class, \Journal\Domain\Models\MarkDispute::class, \Journal\Domain\Models\Submission::class, \Journal\Domain\Models\Assignment::class, \Journal\Domain\Models\ClassSession::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        $attachments = $this->app->make(AttachableRegistry::class);
        $attachments->register(attachableType: Submission::class, visibility: $this->app->make(JournalAttachmentVisibility::class));
        $attachments->register(attachableType: AbsenceEpisode::class, visibility: $this->app->make(JournalAttachmentVisibility::class));

        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
