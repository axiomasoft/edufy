<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Files\Contracts\ArchiveAttachments;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;
use Platform\Contracts\StateMachinePort;
use SchoolOrg\Contracts\JournalSubjectReader;

final readonly class ReviewAndReturnAction
{
    public function __construct(
        private StateMachinePort $machine,
        private ArchiveAttachments $archives,
        private MarkWriter $marks,
        private JournalPolicy $policy,
        private JournalSubjectReader $subjects,
    ) {}

    public function return(string $submissionId, string $actorId, string $value, ?string $feedback = null): void
    {
        DB::transaction(function () use ($submissionId, $actorId, $value, $feedback): void {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
            $assignment = Assignment::query()->findOrFail($submission->assignment_id);
            $subject = $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());
            if ($subject->scaleId === null) {
                throw new JournalException('Преподаванию не назначена шкала оценивания.');
            }
            $termId = $this->termId(assignment: $assignment, submission: $submission);
            if ($submission->status->value === 'submitted') {
                $this->machine->fire(edge: 'submission.review_without_ai', subjectType: 'submission', subjectId: $submissionId, actorId: $actorId);
            }
            if ($submission->status->value === 'ai_checked') {
                $this->machine->fire(edge: 'submission.review_ai', subjectType: 'submission', subjectId: $submissionId, actorId: $actorId);
            }
            if (! in_array($submission->fresh()->status->value, ['late', 'teacher_reviewed'], true)) {
                throw new JournalException('Сдача ещё не готова к возврату.');
            }
            $mark = $this->marks->record(input: new MarkInput(studentId: $submission->student_id, classSubjectId: $assignment->classSubjectId(), kind: 'homework', value: $value, scaleId: $subject->scaleId, classSessionId: $assignment->class_session_id, termId: $termId, comment: $feedback, assignmentId: $assignment->id, submissionId: $submission->id), actorId: $actorId);
            Submission::query()->whereKey($submissionId)->update(['mark_id' => $mark->id, 'reviewed_by' => $actorId, 'reviewed_at' => now(), 'teacher_feedback' => $feedback]);
            $this->machine->fire(edge: 'submission.return', subjectType: 'submission', subjectId: $submissionId, actorId: $actorId);
            $this->archives->archive(attachableType: Submission::class, attachableId: $submissionId);
        });
    }

    private function termId(Assignment $assignment, Submission $submission): string
    {
        if ($assignment->term_id !== null && $submission->term_id === $assignment->term_id) {
            return $assignment->term_id;
        }
        if ($assignment->term_id !== null || $submission->term_id !== null) {
            throw new JournalException('Сдача и задание должны хранить один учебный период.');
        }
        $date = $assignment->class_session_id === null
            ? now()->toDateString()
            : ClassSession::query()->findOrFail($assignment->class_session_id)->date->toDateString();
        $terms = $this->subjects->resolveTerms(subjectId: $assignment->classSubjectId(), date: $date);
        if (! $terms->isUnambiguous()) {
            throw new JournalException('Для выдачи задания должен существовать ровно один применимый учебный период.');
        }
        $termId = $terms->term()->id;
        Assignment::query()->whereKey($assignment->id)->update(['term_id' => $termId]);
        Submission::query()->whereKey($submission->id)->update(['term_id' => $termId]);

        return $termId;
    }
}
