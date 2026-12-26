<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Ai;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Illuminate\Support\Facades\DB;
use Journal\Application\Homework\HomeworkAiIntent;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentRunRequest;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Contracts\AiCheckPort;
use Journal\Contracts\JournalException;
use Journal\Domain\Enums\SubmissionStatus;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use LogicException;
use Throwable;

final readonly class AiCheckPortAdapter implements AiCheckPort
{
    public function __construct(
        private AgentRunner $runner,
        private AgentTaskReader $tasks,
        private StateMachinePort $machine,
        private JournalPolicy $policy,
    ) {}

    public function request(string $submissionId, string $actorId): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('AI requests must run after the SQL transaction commits.');
        }

        $intent = DB::transaction(function () use ($submissionId, $actorId): array {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
            $assignment = Assignment::query()->findOrFail($submission->assignment_id);
            if ($actorId !== $submission->student_id) {
                $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());
            }
            if (! in_array($submission->status, [SubmissionStatus::Submitted, SubmissionStatus::AiChecked], true)) {
                throw new JournalException('AI-проверка доступна только для сданной работы.');
            }

            return HomeworkAiIntent::remember($submission, $assignment, $actorId);
        });

        if (in_array($intent['state'], ['applied', 'superseded'], true)) {
            return;
        }

        if ($intent['handle'] === null) {
            try {
                // Concurrent deliveries are the SAME operation, including after a crash/lost reply.
                $handle = $this->runner->run(new AgentRunRequest(...[
                    ...$intent['request'], 'operationId' => $intent['operation_id'],
                ]));
            } catch (Throwable $error) {
                DB::transaction(function () use ($submissionId): void {
                    $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
                    $current = $submission->ai_check_intent;
                    if ($current['handle'] === null) {
                        $current['state'] = 'unknown';
                        $submission->forceFill(['ai_check_intent' => $current])->save();
                    }
                });
                throw $error;
            }

            // Keep the answered handle even when preview reads or the final local transaction fail.
            $intent = DB::transaction(function () use ($submissionId, $handle): array {
                $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
                $current = $submission->ai_check_intent;
                if ($current['handle'] !== null && $current['handle']['task_id'] !== $handle->taskId) {
                    throw new JournalException('AI returned conflicting tasks for one operation.');
                }
                if ($current['handle'] === null) {
                    $current['handle'] = ['task_id' => $handle->taskId, 'status' => $handle->status];
                    $current['state'] = 'accepted';
                    $submission->forceFill(['ai_check_intent' => $current])->save();
                }

                return $current;
            });
        }

        if (! in_array($intent['state'], ['applied', 'superseded'], true)) {
            $this->mirrorPreview($submissionId, $intent['handle']['task_id']);
        }
    }

    private function mirrorPreview(string $submissionId, string $taskId): void
    {
        if (! $this->tasks->isAwaitingConfirmation(taskId: $taskId)) {
            return;
        }

        $output = $this->tasks->output(taskId: $taskId);
        $preview = is_array($output['preview'] ?? null) ? $output['preview'] : [];
        DB::transaction(function () use ($submissionId, $taskId, $preview): void {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
            $intent = $submission->ai_check_intent;
            if (in_array($intent['state'], ['applied', 'superseded'], true)) {
                return;
            }
            if (! in_array($submission->status, [SubmissionStatus::Submitted, SubmissionStatus::AiChecked], true)
                || ($submission->ai_task_id !== null && $submission->ai_task_id !== $taskId)) {
                $intent['state'] = 'superseded';
                $submission->forceFill(['ai_check_intent' => $intent])->save();

                return;
            }
            $intent['state'] = 'applied';
            $submission->forceFill([
                'ai_task_id' => $taskId,
                'ai_feedback' => $preview['ai_feedback'] ?? null,
                'ai_suggested_value' => is_string($preview['ai_suggested_value'] ?? null) ? $preview['ai_suggested_value'] : null,
                'ai_confidence' => is_numeric($preview['ai_confidence'] ?? null) ? (float) $preview['ai_confidence'] : null,
                'ai_check_intent' => $intent,
            ])->save();

            if ($submission->status === SubmissionStatus::Submitted) {
                $this->machine->fire(
                    edge: 'submission.ai_checked',
                    subjectType: 'submission',
                    subjectId: $submissionId,
                    actorId: null,
                );
            }
        });
    }
}
