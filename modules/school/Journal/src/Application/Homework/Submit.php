<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Journal\Application\Marks\JournalEvents;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\AiCheckPort;
use Journal\Contracts\JournalException;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Events\HomeworkSubmitted;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;

final readonly class Submit implements SubmissionWriter
{
    public function __construct(
        private StateMachinePort $machine,
        private AiCheckPort $ai,
        private SettingsPort $settings,
        private AuditPort $audit,
        private JournalEvents $events,
        private JournalPolicy $policy,
    ) {}

    public function submit(string $submissionId, string $studentId, ?string $contentText = null, ?array $answers = null): void
    {
        DB::transaction(function () use ($submissionId, $studentId, $contentText, $answers): void {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
            if ($submission->student_id !== $studentId) {
                throw new JournalException('Сдать работу может только её ученик.');
            }
            $assignment = Assignment::query()->findOrFail($submission->assignment_id);
            $submission->forceFill(['content_text' => $contentText, 'answers' => $answers, 'submitted_at' => now()])->save();
            $this->machine->fire(edge: 'submission.submit', subjectType: 'submission', subjectId: $submissionId, actorId: $studentId);
            $mode = $this->settings->resolve(key: 'ai.homework_check_mode', scopeIds: ['school' => $assignment->school_id, 'class_subject' => $assignment->classSubjectId()]);
            if ($mode === 'auto_on_submit') {
                HomeworkAiIntent::remember($submission, $assignment, $studentId);
                // Also waits for an enclosing transaction; a rollback discards both intent and callback.
                DB::afterCommit(function () use ($submission, $submissionId, $studentId, $mode): void {
                    try {
                        $this->ai->request(submissionId: $submissionId, actorId: $studentId);
                    } catch (JournalException|CapabilityUnavailable $exception) {
                        $this->auditUnavailable(submission: $submission, actorId: $studentId, mode: $mode, reason: $exception->getMessage());
                    }
                });
            }
            $this->events->publish(class: HomeworkSubmitted::class, payload: ['submission_id' => $submission->id, 'assignment_id' => $assignment->id, 'student_id' => $studentId], actorId: $studentId);
        });
    }

    public function createRetake(string $submissionId, string $actorId): string
    {
        return DB::transaction(function () use ($submissionId, $actorId): string {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
            $assignment = Assignment::query()->findOrFail($submission->assignment_id);
            $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());
            if ($submission->status->value !== 'returned') {
                throw new JournalException('Пересдача доступна только после возврата предыдущей попытки.');
            }
            $maxAttempt = 0;
            foreach (Submission::query()
                ->where('assignment_id', $submission->assignment_id)
                ->where('student_id', $submission->student_id)
                ->lockForUpdate()
                ->pluck('attempt')
                ->all() as $attemptNo) {
                if (is_int($attemptNo)) {
                    $maxAttempt = max($maxAttempt, $attemptNo);
                }
            }
            $attempt = $maxAttempt + 1;

            return Submission::query()->create([
                'school_id' => $submission->school_id,
                'assignment_id' => $submission->assignment_id,
                'student_id' => $submission->student_id,
                'term_id' => $submission->term_id,
                'attempt' => $attempt,
                'status' => 'assigned',
            ])->id;
        });
    }

    private function auditUnavailable(Submission $submission, string $actorId, string $mode, string $reason): void
    {
        $this->audit->write(new AuditRecord(
            action: 'journal.homework.ai_unavailable',
            actorId: $actorId,
            schoolId: $submission->school_id,
            objectType: 'submission',
            objectId: $submission->id,
            payload: ['mode' => $mode, 'reason' => $reason],
        ));
    }
}
