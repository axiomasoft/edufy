<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Illuminate\Support\Facades\DB;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;

final readonly class ConfirmAiCheck
{
    public function __construct(
        private StateMachinePort $machine,
        private TaskConfirmation $confirmation,
        private AgentTaskReader $tasks,
        private MarkWriter $marks,
        private ArchiveAttachments $archives,
        private JournalPolicy $policy,
        private ResolveSubmissionTerm $terms,
    ) {}

    public function confirm(string $submissionId, string $actorId, string $value, ?string $feedback = null): void
    {
        DB::transaction(function () use ($submissionId, $actorId, $value, $feedback): void {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
            $assignment = Assignment::query()->findOrFail($submission->assignment_id);
            $subject = $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());
            if ($subject->scaleId === null) {
                throw new JournalException('Преподаванию не назначена шкала оценивания.');
            }
            if ($submission->status->value !== 'ai_checked' || ! is_string($submission->ai_task_id)) {
                throw new JournalException('Подтверждение AI доступно только после проверки AI.');
            }
            if (! $this->tasks->isAwaitingConfirmation(taskId: $submission->ai_task_id)) {
                throw new JournalException('Прогон AI должен ожидать подтверждения.');
            }

            $outputBefore = $this->tasks->output(taskId: $submission->ai_task_id);
            $this->confirmation->confirm(taskId: $submission->ai_task_id, actorId: $actorId);

            $termId = $this->terms->resolve(assignment: $assignment, submission: $submission);
            $mark = $this->marks->recordAiConfirmed(
                input: new MarkInput(
                    studentId: $submission->student_id,
                    classSubjectId: $assignment->classSubjectId(),
                    kind: 'homework',
                    value: $value,
                    scaleId: $subject->scaleId,
                    classSessionId: $assignment->class_session_id,
                    termId: $termId,
                    comment: $feedback,
                    assignmentId: $assignment->id,
                    submissionId: $submission->id,
                ),
                actorId: $actorId,
                aiTaskId: $submission->ai_task_id,
            );

            Submission::query()->whereKey($submissionId)->update([
                'mark_id' => $mark->id,
                'reviewed_by' => $actorId,
                'reviewed_at' => now(),
                'teacher_feedback' => $feedback,
            ]);

            $this->machine->fire(edge: 'submission.review_ai', subjectType: 'submission', subjectId: $submissionId, actorId: $actorId);
            $this->machine->fire(edge: 'submission.return', subjectType: 'submission', subjectId: $submissionId, actorId: $actorId);
            $this->archives->archive(attachableType: Submission::class, attachableId: $submissionId);

            $outputAfter = $this->tasks->output(taskId: $submission->ai_task_id);
            if ($outputAfter !== $outputBefore) {
                throw new JournalException('Подтверждение не должно изменять ai_tasks.output.');
            }
        });
    }
}
