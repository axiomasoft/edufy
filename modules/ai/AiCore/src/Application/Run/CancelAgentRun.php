<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Validation\ValidationException;

final readonly class CancelAgentRun
{
    private const CANCELLABLE = [
        AiTaskStatus::Queued,
        AiTaskStatus::Running,
        AiTaskStatus::AwaitingConfirmation,
    ];

    public function __construct(private StateMachinePort|false|null $machines = null) {}

    public function execute(string $taskId, ?string $actorId = null): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.run.cancelagentrun.execute', 'ai');
        $task = AiTask::query()->whereKey($taskId)->firstOrFail();
        if (! in_array($task->status, self::CANCELLABLE, true)) {
            throw ValidationException::withMessages(['task_id' => ['Отмена недоступна из текущего статуса.']]);
        }

        RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'task.cancel',
            subjectType: 'ai_task',
            subjectId: $taskId,
            actorId: $actorId,
        );
    }
}
