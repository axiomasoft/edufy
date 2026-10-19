<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Ai;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentRunRequest;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Contracts\AiCheckPort;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;

final readonly class AiCheckPortAdapter implements AiCheckPort
{
    public function __construct(
        private AgentRunner $runner,
        private AgentTaskReader $tasks,
        private StateMachinePort $machine,
    ) {}

    public function request(string $submissionId, string $actorId): void
    {
        $submission = Submission::query()->whereKey($submissionId)->firstOrFail();
        $assignment = Assignment::query()->findOrFail($submission->assignment_id);
        if (! in_array($submission->status->value, ['submitted', 'ai_checked'], true)) {
            throw new JournalException('AI-проверка доступна только для сданной работы.');
        }

        $handle = $this->runner->run(request: new AgentRunRequest(
            agentCode: 'homework_check',
            schoolId: $submission->school_id,
            input: [
                'assignment_description' => $assignment->description,
                'content_text' => $submission->content_text,
                'answers' => $submission->answers,
            ],
            subjectType: 'jrn_submissions',
            subjectId: $submissionId,
            studentId: $submission->student_id,
            initiatedBy: $actorId,
        ));

        if ($handle->status === 'awaiting_confirmation' || $handle->reused) {
            $this->mirrorPreview(submissionId: $submissionId, taskId: $handle->taskId);
        }
    }

    private function mirrorPreview(string $submissionId, string $taskId): void
    {
        if (! $this->tasks->isAwaitingConfirmation(taskId: $taskId)) {
            return;
        }

        $output = $this->tasks->output(taskId: $taskId);
        $preview = is_array($output['preview'] ?? null) ? $output['preview'] : [];
        Submission::query()->whereKey($submissionId)->update([
            'ai_task_id' => $taskId,
            'ai_feedback' => $preview['ai_feedback'] ?? null,
            'ai_suggested_value' => is_string($preview['ai_suggested_value'] ?? null) ? $preview['ai_suggested_value'] : null,
            'ai_confidence' => is_numeric($preview['ai_confidence'] ?? null) ? (float) $preview['ai_confidence'] : null,
        ]);

        $submission = Submission::query()->whereKey($submissionId)->firstOrFail();
        if ($submission->status->value === 'submitted') {
            $this->machine->fire(
                edge: 'submission.ai_checked',
                subjectType: 'submission',
                subjectId: $submissionId,
                actorId: null,
            );
        }
    }
}
