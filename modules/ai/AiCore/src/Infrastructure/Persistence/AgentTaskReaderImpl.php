<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Persistence;

use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Run\ReadRunEntitlement;
use AiCore\Application\Run\RunPaymentGuard;
use AiCore\Application\Run\RunTerminationGuard;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class AgentTaskReaderImpl implements AgentTaskReader
{
    public function status(string $taskId): string
    {
        OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.status');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null) {
            throw new LogicException('Ai task not found.');
        }

        return $task->status->value;
    }

    public function output(string $taskId): ?array
    {
        OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.output');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null || ! app(RunPaymentGuard::class)->captured($task)) {
            return null;
        }
        if (! app(ReadRunEntitlement::class)->isGranted($task)
            || ((bccomp($task->credits_cost, '0', 4) > 0 || $task->reservation_id !== null) && ! $this->hasCurrentConsent($task))) {
            return null;
        }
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
        OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.isAwaitingConfirmation');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null) {
            return false;
        }

        return $task->status === AiTaskStatus::AwaitingConfirmation;
    }

    public function isAttested(string $taskId): bool
    {
        OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.isAttested');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null) {
            return false;
        }

        if (! app(RunPaymentGuard::class)->captured($task) || ! in_array($task->status, [AiTaskStatus::Confirmed, AiTaskStatus::Completed], true)) {
            return false;
        }
        if (! app(ReadRunEntitlement::class)->isGranted($task)) {
            return false;
        }

        // Attestation is read by owner commands at acceptance time; a historical consent is insufficient.
        return $this->hasCurrentConsent($task);
    }

    private function hasCurrentConsent(AiTask $task): bool
    {
        return $task->student_id === null || app(ConsentService::class)->isGranted(
            studentId: $task->student_id, type: 'personal_data', schoolId: $task->school_id,
        );
    }

    public function isCancellable(string $taskId): bool
    {
        OwnerAdmission::require('ai.infrastructure.persistence.agenttaskreaderimpl.isCancellable');
        $task = AiTask::query()->whereKey($taskId)->first();
        if ($task === null) {
            return false;
        }

        return in_array($task->status, [
            AiTaskStatus::Queued,
            AiTaskStatus::Running,
            AiTaskStatus::AwaitingConfirmation,
        ], true) && app(RunTerminationGuard::class)->blockReason(snapshot: $task->toArray(), edge: 'task.cancel') === null;
    }
}
