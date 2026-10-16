<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;

final readonly class RunTerminationGuard
{
    /** @param array<string, mixed> $snapshot */
    public function blockReason(array $snapshot, string $edge): ?string
    {
        $taskId = $snapshot['id'];
        if (is_string($snapshot['credit_account_id'] ?? null) && ! is_string($snapshot['reservation_id'] ?? null)
            && in_array($edge, ['task.complete', 'task.fail', 'task.timeout', 'task.cancel', 'task.reject'], true)) {
            return 'Legacy credit-account task requires operator review before termination.';
        }
        if (in_array($edge, ['task.complete', 'task.fail', 'task.timeout', 'task.cancel', 'task.reject'], true)) {
            $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $snapshot['school_id'])->where('task_id', $taskId)->first();
            if (in_array($execution?->state, [AiRunExecution::RUNNING, AiRunExecution::UNCERTAIN], true)) {
                return 'Unknown provider outcome must be reconciled before terminating the task.';
            }
        }
        if (in_array($edge, ['task.cancel', 'task.fail', 'task.timeout', 'task.reject'], true) && is_string($snapshot['reservation_id'] ?? null)) {
            $payment = AiRunIntent::query()->where('ai_run_intents.school_id', $snapshot['school_id'])->where('task_id', $taskId)->first();
            if ($payment?->settlement_action === 'capture' && ($payment->state !== 'captured'
                || in_array($snapshot['status'] ?? null, [AiTaskStatus::Queued, AiTaskStatus::Running, 'queued', 'running'], true))) {
                return 'Capture outcome must be reconciled before terminating the task.';
            }
        }

        return null;
    }
}
