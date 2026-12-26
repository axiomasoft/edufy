<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Contracts\TaskConfirmation;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class ConfirmAgentRun implements TaskConfirmation
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private CompleteAgentRun|false|null $complete = null,
    ) {}

    public function confirm(string $taskId, string $actorId, ?ConfirmRunAdmission $admission = null): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.run.confirmagentrun.confirm', 'ai');
        DB::transaction(function () use ($taskId, $actorId, $admission): void {
            $task = AiTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
            if ($task->status !== AiTaskStatus::AwaitingConfirmation) {
                throw ValidationException::withMessages(['task_id' => ['Подтверждение доступно только из awaiting_confirmation.']]);
            }

            if ($admission === null) {
                $this->assertAcceptanceAllowed($task, $actorId);
            } else {
                $admission->assertCurrent($task, $actorId);
            }
            app(RunPaymentGuard::class)->assertCaptured($task);

            RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: 'task.confirm',
                subjectType: 'ai_task',
                subjectId: $taskId,
                actorId: $actorId,
                payload: ['confirmed_by' => $actorId],
            );

            RuntimeOwnerAdmission::resolveCollaborator($this->complete, CompleteAgentRun::class)->execute(taskId: $taskId, actorId: $actorId);
        });
    }

    /** Confirms only the AI proposal. Domain authorization and application belong to the owner command. */
    public function assertAcceptanceAllowed(AiTask $task, string $actorId): void
    {
        $this->assertInitiator(task: $task, actorId: $actorId);
        if ($task->student_id !== null && ! app(ConsentService::class)->isGranted(
            studentId: $task->student_id, type: 'personal_data', schoolId: $task->school_id,
        )) {
            throw ValidationException::withMessages(['consent' => ['Для принятия предложения требуется действующее согласие.']]);
        }
    }

    public function reject(string $taskId, string $actorId, string $reason): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.run.confirmagentrun.reject', 'ai');
        if ($reason === '') {
            throw new LogicException('rejected_reason is required.');
        }

        DB::transaction(function () use ($taskId, $actorId, $reason): void {
            $task = AiTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
            $this->assertInitiator(task: $task, actorId: $actorId);
            if ($task->status === AiTaskStatus::Rejected) {
                return;
            }
            if ($task->status !== AiTaskStatus::AwaitingConfirmation) {
                throw ValidationException::withMessages(['task_id' => ['Отклонение доступно только из awaiting_confirmation.']]);
            }

            RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: 'task.reject',
                subjectType: 'ai_task',
                subjectId: $taskId,
                actorId: $actorId,
                payload: ['reason' => $reason],
            );
        });
    }

    private function assertInitiator(AiTask $task, string $actorId): void
    {
        if ($actorId === '' || $task->initiated_by !== $actorId) {
            throw ValidationException::withMessages(['actor_id' => ['Изменить предложение может только инициатор.']]);
        }
    }
}
