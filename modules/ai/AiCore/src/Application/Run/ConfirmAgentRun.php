<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\TaskConfirmation;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class ConfirmAgentRun implements TaskConfirmation
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private CompleteAgentRun|false|null $complete = null,
    ) {}

    public function confirm(string $taskId, string $actorId): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.run.confirmagentrun.confirm');
        DB::transaction(function () use ($taskId, $actorId): void {
            $task = AiTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
            if ($task->status !== AiTaskStatus::AwaitingConfirmation) {
                throw ValidationException::withMessages(['task_id' => ['Подтверждение доступно только из awaiting_confirmation.']]);
            }

            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                edge: 'task.confirm',
                subjectType: 'ai_task',
                subjectId: $taskId,
                actorId: $actorId,
                payload: ['confirmed_by' => $actorId],
            );

            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->complete, \AiCore\Application\Run\CompleteAgentRun::class)->execute(taskId: $taskId, actorId: $actorId);
        });
    }

    public function reject(string $taskId, string $actorId, string $reason): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.run.confirmagentrun.reject');
        if ($reason === '') {
            throw new LogicException('rejected_reason is required.');
        }

        DB::transaction(function () use ($taskId, $actorId, $reason): void {
            $task = AiTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
            if ($task->status === AiTaskStatus::Rejected) {
                return;
            }
            if ($task->status !== AiTaskStatus::AwaitingConfirmation) {
                throw ValidationException::withMessages(['task_id' => ['Отклонение доступно только из awaiting_confirmation.']]);
            }

            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                edge: 'task.reject',
                subjectType: 'ai_task',
                subjectId: $taskId,
                actorId: $actorId,
                payload: ['reason' => $reason],
            );
        });
    }
}
