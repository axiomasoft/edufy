<?php

declare(strict_types=1);

namespace Journal\Application\HomeworkDecision;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Application\Homework\ResolveSubmissionTerm;
use Journal\Application\Marks\CurrentMarkWriter;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;

final readonly class PersistHomeworkDecisionEffect
{
    public function __construct(
        private AgentTaskReader $tasks,
        private JournalPolicy $policy,
        private MarkWriter $marks,
        private StateMachinePort $machine,
        private ResolveSubmissionTerm $terms,
        private ApplyHomeworkArchiveIntent $archiveIntent,
    ) {}

    /**
     * @return array{effect_id: string, mark_id: ?string, mark_value: ?string, state: string, recovered: bool}
     */
    public function persist(
        string $schoolId,
        string $submissionId,
        string $actorId,
        ?string $aiTaskId,
        string $decisionOperationId,
        string $decisionKind,
        ?string $markValue,
        ?string $teacherFeedback,
        bool $requiresArchive,
        bool $isRemoteReplay = false,
    ): array {
        // Only a new AI mark needs a remote attestation. A committed mark is its own local receipt.
        $recordsMark = in_array($decisionKind, ['record_official_mark', 'confirm_ai_check', 'review_and_return'], true);
        $aiMarks = null;
        if ($recordsMark && $aiTaskId !== null && Submission::query()->findOrFail($submissionId)->mark_id === null) {
            if (DB::transactionLevel() !== 0) {
                throw new \LogicException('Task attestation requires a committed transaction boundary.');
            }
            if (! $this->tasks->isAttested(taskId: $aiTaskId)) {
                throw new JournalException('AI-подтверждённая оценка допустима только при подтверждённом ai_task_id.');
            }
            $aiMarks = $this->writerForAttestedTask($aiTaskId);
        }

        return DB::transaction(function () use (
            $schoolId,
            $submissionId,
            $actorId,
            $aiTaskId,
            $decisionOperationId,
            $decisionKind,
            $markValue,
            $teacherFeedback,
            $recordsMark,
            $requiresArchive,
            $isRemoteReplay,
            $aiMarks,
        ): array {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();

            $existing = DB::table('jrn_homework_effects')
                ->where('jrn_homework_effects.school_id', $schoolId)
                ->where('decision_operation_id', $decisionOperationId)
                ->lockForUpdate()
                ->first();

            $assignment = Assignment::query()->findOrFail($submission->assignment_id);
            $subject = $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());

            if ($existing !== null && ($existing->submission_id !== $submissionId || $existing->decision_kind !== $decisionKind)) {
                throw new JournalException('Операция уже связана с другим решением.');
            }
            if ($existing !== null && $existing->state !== 'pending_local') {
                if ($existing->state === 'archive_pending') {
                    DB::afterCommit(fn () => $this->archiveIntent->dispatchBestEffort($existing->id));
                }
                $existingMarkValue = $existing->mark_id !== null
                    ? Mark::query()->whereKey($existing->mark_id)->value('value')
                    : null;

                return [
                    'effect_id' => (string) $existing->id,
                    'mark_id' => $existing->mark_id !== null ? (string) $existing->mark_id : null,
                    'mark_value' => $existingMarkValue,
                    'state' => (string) $existing->state,
                    'recovered' => false,
                ];
            }

            if ($decisionKind === 'confirm_ai_check' && ($submission->status->value !== 'ai_checked' || $submission->ai_task_id !== $aiTaskId)) {
                throw new JournalException('Проверка AI уже изменилась.');
            }
            if ($decisionKind === 'review_and_return' && ! in_array($submission->status->value, ['submitted', 'ai_checked', 'late', 'teacher_reviewed'], true)) {
                throw new JournalException('Сдача ещё не готова к возврату.');
            }

            if ($submission->status->value === 'ai_checked') {
                $this->machine->fire(
                    edge: 'submission.review_ai',
                    subjectType: 'submission',
                    subjectId: $submissionId,
                    actorId: $actorId,
                );
            } elseif ($submission->status->value === 'submitted') {
                $this->machine->fire(
                    edge: 'submission.review_without_ai',
                    subjectType: 'submission',
                    subjectId: $submissionId,
                    actorId: $actorId,
                );
            }

            $markId = null;
            $recordedValue = null;
            $targetState = $requiresArchive ? 'archive_pending' : 'mark_recorded';
            $archiveKey = $requiresArchive ? "jrn:archive:{$schoolId}:{$submissionId}:{$decisionOperationId}" : null;

            if ($recordsMark) {
                if ($subject->scaleId === null) {
                    throw new JournalException('Преподаванию не назначена шкала оценивания.');
                }

                if ($submission->mark_id !== null) {
                    $mark = Mark::query()->findOrFail($submission->mark_id);
                } else {
                    $termId = $this->terms->resolve(assignment: $assignment, submission: $submission);
                    $input = new MarkInput(
                        studentId: $submission->student_id,
                        classSubjectId: $assignment->classSubjectId(),
                        kind: 'homework',
                        value: (string) $markValue,
                        scaleId: $subject->scaleId,
                        classSessionId: $assignment->class_session_id,
                        termId: $termId,
                        comment: $teacherFeedback,
                        assignmentId: $assignment->id,
                        submissionId: $submission->id,
                    );

                    if ($aiTaskId !== null && $aiMarks === null) {
                        throw new JournalException('Для новой оценки требуется подтверждение AI.');
                    }
                    $mark = $aiMarks !== null
                        ? $aiMarks->recordAiConfirmed(input: $input, actorId: $actorId, aiTaskId: $aiTaskId)
                        : $this->marks->record(input: $input, actorId: $actorId);
                }

                $markId = $mark->id;
                $recordedValue = $mark->value;

                Submission::query()->whereKey($submissionId)->update([
                    'mark_id' => $mark->id,
                    'reviewed_by' => $actorId,
                    'reviewed_at' => $submission->reviewed_at ?? now(),
                    'teacher_feedback' => $teacherFeedback,
                ]);

                if ($submission->fresh()?->status->value !== 'returned') {
                    $this->machine->fire(
                        edge: 'submission.return',
                        subjectType: 'submission',
                        subjectId: $submissionId,
                        actorId: $actorId,
                    );
                }
            } else {
                Submission::query()->whereKey($submissionId)->update([
                    'reviewed_by' => $actorId,
                    'reviewed_at' => now(),
                    'teacher_feedback' => $teacherFeedback,
                ]);
            }

            $now = now();
            $effectId = $existing->id ?? (string) Str::uuid7();
            $attributes = [
                'state' => $targetState,
                'mark_id' => $markId,
                'archive_idempotency_key' => $archiveKey,
                'next_retry_at' => $requiresArchive ? $now : null,
                'completed_at' => $requiresArchive ? null : $now,
                'updated_at' => $now,
            ];
            if ($existing === null) {
                DB::table('jrn_homework_effects')->insert([
                    ...$attributes,
                    'id' => $effectId,
                    'school_id' => $schoolId,
                    'submission_id' => $submissionId,
                    'decision_operation_id' => $decisionOperationId,
                    'decision_kind' => $decisionKind,
                    'created_at' => $now,
                ]);
            } else {
                DB::table('jrn_homework_effects')
                    ->where('jrn_homework_effects.school_id', $schoolId)
                    ->where('id', $effectId)
                    ->where('state', 'pending_local')
                    ->update($attributes);
            }
            if ($requiresArchive) {
                DB::afterCommit(fn () => $this->archiveIntent->dispatchBestEffort($effectId));
            }

            return [
                'effect_id' => $effectId,
                'mark_id' => $markId,
                'mark_value' => $recordedValue,
                'state' => $targetState,
                'recovered' => $isRemoteReplay,
            ];
        });
    }

    /** Bind the already-read fact only to this mark writer. Other requests retain their own reader. */
    private function writerForAttestedTask(string $attestedTaskId): MarkWriter
    {
        if (! $this->marks instanceof CurrentMarkWriter) {
            return $this->marks;
        }

        $attestation = new class($attestedTaskId) implements AgentTaskReader
        {
            public function __construct(private readonly string $attestedTaskId) {}

            public function isAttested(string $taskId): bool
            {
                return $taskId === $this->attestedTaskId;
            }

            public function output(string $taskId): ?array
            {
                throw new \LogicException('Only the task attestation was read.');
            }

            public function status(string $taskId): string
            {
                throw new \LogicException('Only the task attestation was read.');
            }

            public function isAwaitingConfirmation(string $taskId): bool
            {
                throw new \LogicException('Only the task attestation was read.');
            }

            public function isCancellable(string $taskId): bool
            {
                throw new \LogicException('Only the task attestation was read.');
            }
        };

        return app()->makeWith(CurrentMarkWriter::class, ['tasks' => $attestation]);
    }
}
