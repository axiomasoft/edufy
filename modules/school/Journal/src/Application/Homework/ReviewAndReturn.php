<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Illuminate\Support\Facades\DB;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;

final readonly class ReviewAndReturn
{
    public function __construct(
        private StateMachinePort $machine,
        private ArchiveAttachments $archives,
        private MarkWriter $marks,
        private JournalPolicy $policy,
        private ResolveSubmissionTerm $terms,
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
            $termId = $this->terms->resolve(assignment: $assignment, submission: $submission);
            if ($submission->status->value === 'submitted') {
                $this->machine->fire(edge: 'submission.review_without_ai', subjectType: 'submission', subjectId: $submissionId, actorId: $actorId);
            }
            if ($submission->status->value === 'ai_checked') {
                $this->machine->fire(edge: 'submission.review_ai', subjectType: 'submission', subjectId: $submissionId, actorId: $actorId);
            }
            if (! in_array($submission->fresh()?->status->value, ['late', 'teacher_reviewed'], true)) {
                throw new JournalException('Сдача ещё не готова к возврату.');
            }
            $mark = $this->marks->record(input: new MarkInput(studentId: $submission->student_id, classSubjectId: $assignment->classSubjectId(), kind: 'homework', value: $value, scaleId: $subject->scaleId, classSessionId: $assignment->class_session_id, termId: $termId, comment: $feedback, assignmentId: $assignment->id, submissionId: $submission->id), actorId: $actorId);
            Submission::query()->whereKey($submissionId)->update(['mark_id' => $mark->id, 'reviewed_by' => $actorId, 'reviewed_at' => now(), 'teacher_feedback' => $feedback]);
            $this->machine->fire(edge: 'submission.return', subjectType: 'submission', subjectId: $submissionId, actorId: $actorId);
            $this->archives->archive(attachableType: Submission::class, attachableId: $submissionId);
        });
    }
}
