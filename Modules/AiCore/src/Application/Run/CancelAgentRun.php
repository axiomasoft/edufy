<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\StateMachinePort;

final readonly class CancelAgentRun
{
    private const CANCELLABLE = [
        AiTaskStatus::Queued,
        AiTaskStatus::Running,
        AiTaskStatus::AwaitingConfirmation,
    ];

    public function __construct(private StateMachinePort $machines) {}

    public function execute(string $taskId, ?string $actorId = null): void
    {
        $task = AiTask::query()->whereKey($taskId)->firstOrFail();
        if (! in_array($task->status, self::CANCELLABLE, true)) {
            throw ValidationException::withMessages(['task_id' => ['Отмена недоступна из текущего статуса.']]);
        }

        $this->machines->fire(
            edge: 'task.cancel',
            subjectType: 'ai_task',
            subjectId: $taskId,
            actorId: $actorId,
        );
    }
}
