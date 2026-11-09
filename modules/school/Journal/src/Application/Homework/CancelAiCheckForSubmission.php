<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Journal\Application\Ports\Ai\AgentRunCancellation;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Submission;

final readonly class CancelAiCheckForSubmission
{
    public function __construct(
        private AgentRunCancellation $cancellation,
        private AgentTaskReader $tasks,
    ) {}

    public function execute(string $submissionId, ?string $actorId = null): void
    {
        $submission = Submission::query()->whereKey($submissionId)->firstOrFail();
        if (! is_string($submission->ai_task_id)) {
            return;
        }

        if (! $this->tasks->isCancellable(taskId: $submission->ai_task_id)) {
            throw new JournalException('Активный прогон AI для отмены не найден.');
        }

        $this->cancellation->cancel(taskId: $submission->ai_task_id, actorId: $actorId);
        Submission::query()->whereKey($submissionId)->update(['ai_task_id' => null]);
    }
}
