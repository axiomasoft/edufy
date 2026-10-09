<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Persistence;

use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class AgentTaskReaderImpl implements AgentTaskReader
{
    public function status(string $taskId): string
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.status');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null) {
            throw new LogicException('Ai task not found.');
        }

        return $task->status->value;
    }

    public function output(string $taskId): ?array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.output');
        $row = DB::table('ai_task_payloads')
            ->where('ai_task_id', $taskId)
            ->orderByDesc('created_at')
            ->value('output');

        if ($row === null) {
            return null;
        }

        if (is_array($row)) {
            /** @var array<string, mixed> $row */
            return $row;
        }

        if (! is_string($row)) {
            throw new LogicException('Ai task output must be JSON.');
        }

        $decoded = json_decode($row, true);
        if (! is_array($decoded)) {
            throw new LogicException('Ai task output must decode to an array.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.isAwaitingConfirmation');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null) {
            return false;
        }

        return $task->status === AiTaskStatus::AwaitingConfirmation;
    }

    public function isAttested(string $taskId): bool
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.isAttested');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null) {
            return false;
        }

        return in_array($task->status, [AiTaskStatus::Confirmed, AiTaskStatus::Completed], true);
    }

    public function isCancellable(string $taskId): bool
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.isCancellable');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null) {
            return false;
        }

        return in_array($task->status, [
            AiTaskStatus::Queued,
            AiTaskStatus::Running,
            AiTaskStatus::AwaitingConfirmation,
        ], true);
    }
}
