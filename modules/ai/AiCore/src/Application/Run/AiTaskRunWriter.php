<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\PersonalArtifactWriter;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Events\AiTaskAwaitingConfirmation;
use AiCore\Domain\Events\AiTaskCompleted;
use AiCore\Domain\Events\AiTaskFailed;
use AiCore\Domain\Events\RunCompleted;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Persistence\AiTaskWriteGuard;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final readonly class AiTaskRunWriter
{
    public function __construct(
        private AiTaskWriteGuard|false|null $writes = null,
        private AiTaskEvents|false|null $events = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function create(array $payload, ?string $actorId): string
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: true, operation: 'create');

        RuntimeOwnerAdmission::requireFor('ai.application.run.aitaskrunwriter.create', 'ai');
        if (($payload['credit_account_id'] ?? null) !== null
            || (bccomp((string) $payload['credits_cost'], '0', 4) > 0 && ! is_string($payload['reservation_id'] ?? null))) {
            throw new LogicException('New paid tasks require a durable Commerce reservation; legacy credit accounts are operator work.');
        }
        $task = AiTask::query()->create([
            'agent_id' => $payload['agent_id'],
            'agent_code' => $payload['agent_code'],
            'school_id' => $payload['school_id'],
            'credit_account_id' => $payload['credit_account_id'],
            'reservation_id' => $payload['reservation_id'] ?? null,
            'initiated_by' => $actorId,
            'student_id' => $payload['student_id'],
            'subject_type' => $payload['subject_type'],
            'subject_id' => $payload['subject_id'],
            'status' => AiTaskStatus::Queued->value,
            'confirm_required' => $payload['confirm_required'],
            'estimate' => $payload['estimate'],
            'credits_cost' => $payload['credits_cost'],
            'external_session_id' => $payload['external_session_id'],
            'operation_id' => $payload['operation_id'] ?? null,
            'request_hash' => $payload['request_hash'] ?? null,
        ]);

        $taskId = $task->getKey();
        if (! is_string($taskId)) {
            throw new LogicException('AiTask identifier must be a UUID string.');
        }

        $input = $payload['input'] ?? null;
        if (! is_array($input)) {
            throw new LogicException('Ai task input must be an array.');
        }
        /** @var array<string, mixed> $input */
        $this->writePayload(taskId: $taskId, input: $input, output: null);

        return $taskId;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $output
     */
    public function writePayload(string $taskId, array $input, ?array $output): void
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: true, operation: 'payload');
        $now = now();

        RuntimeOwnerAdmission::requireFor('ai.application.run.aitaskrunwriter.writePayload', 'ai');
        DB::table('ai_task_payloads')->insert([
            'id' => (string) Str::uuid7(),
            'ai_task_id' => $taskId,
            'input' => json_encode($input, JSON_THROW_ON_ERROR),
            'output' => $output === null ? null : json_encode($output, JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
    }

    /** @param array<string, mixed> $output */
    public function writeOutput(string $taskId, array $output): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.run.aitaskrunwriter.writeOutput', 'ai');
        RuntimeOwnerAdmission::resolveCollaborator($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: false, operation: 'payload');
        $task = AiTask::query()->findOrFail($taskId);
        app(RunPaymentGuard::class)->assertCaptured($task);
        $write = function () use ($taskId, $output): void {
            $updated = DB::table('ai_task_payloads')
                ->where('ai_task_id', $taskId)
                ->orderByDesc('created_at')
                ->limit(1)
                ->update(['output' => json_encode($output, JSON_THROW_ON_ERROR)]);
            if ($updated !== 1) {
                throw new LogicException('Ai task payload row is required before writing output.');
            }
        };
        if ($task->student_id !== null && in_array($task->agent_code, ['lesson_summary', 'recommendations'], true)) {
            // Settlement establishes the current exact-subject operation before
            // taking SQL locks. An unprepared caller transaction refuses before IO.
            app(PersonalArtifactWriter::class)->write($task->student_id, $task->school_id, $write);
        } else {
            $write();
        }
    }

    public function recordMetering(string $taskId, string $model, int $tokensIn, int $tokensOut, int $latencyMs): void
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: false, operation: 'meter');
        RuntimeOwnerAdmission::requireFor('ai.application.run.aitaskrunwriter.recordMetering', 'ai');
        AiTask::query()->whereKey($taskId)->update([
            'model' => $model,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'latency_ms' => $latencyMs,
        ]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function transitionAction(string $edge, array $snapshot, array $payload): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.run.aitaskrunwriter.transitionAction', 'ai');
        RuntimeOwnerAdmission::resolveCollaborator($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: false, operation: 'transition');
        $taskId = $this->stringField($snapshot, 'id');
        $agentCode = $this->stringField($snapshot, 'agent_code');
        $blockReason = app(RunTerminationGuard::class)->blockReason(snapshot: $snapshot, edge: $edge);
        if ($blockReason !== null) {
            throw new LogicException($blockReason);
        }
        $updates = match ($edge) {
            'task.start' => ['started_at' => now()],
            'task.await_confirmation' => [],
            'task.complete' => ['finished_at' => now()],
            'task.fail', 'task.timeout' => ['finished_at' => now(), 'error' => is_string($payload['error'] ?? null) ? $payload['error'] : 'failed'],
            'task.confirm' => [
                'confirmed_by' => is_string($payload['confirmed_by'] ?? null) ? $payload['confirmed_by'] : null,
                'confirmed_at' => now(),
            ],
            'task.reject' => ['rejected_reason' => is_string($payload['reason'] ?? null) ? $payload['reason'] : ''],
            'task.cancel' => ['finished_at' => now()],
            default => throw new LogicException("Unsupported ai_task edge [{$edge}]."),
        };

        if ($edge === 'task.complete') {
            app(RunPaymentGuard::class)->assertCaptured(AiTask::query()->findOrFail($taskId));
        }

        if ($updates !== []) {
            AiTask::query()->whereKey($taskId)->update($updates);
        }

        if ($edge === 'task.await_confirmation' && isset($payload['output']) && is_array($payload['output'])) {
            /** @var array<string, mixed> $output */
            $output = $payload['output'];
            $this->writeOutput(taskId: $taskId, output: $output);
            $eventPayload = [
                'task_id' => $taskId,
                'agent_code' => $agentCode,
            ];
            if (is_string($snapshot['subject_id'] ?? null)) {
                $eventPayload['subject_id'] = $snapshot['subject_id'];
            }
            RuntimeOwnerAdmission::resolveCollaborator($this->events, AiTaskEvents::class)->publish(
                class: AiTaskAwaitingConfirmation::class,
                payload: $eventPayload,
                actor: is_string($payload['confirmed_by'] ?? null)
                    ? ['type' => 'user', 'id' => $payload['confirmed_by']]
                    : ['type' => 'system', 'id' => null],
            );
        }

        if ($edge === 'task.complete') {
            RuntimeOwnerAdmission::resolveCollaborator($this->events, AiTaskEvents::class)->publish(
                class: AiTaskCompleted::class,
                payload: [
                    'task_id' => $taskId,
                    'agent_code' => $agentCode,
                    'credits_cost' => is_numeric($snapshot['credits_cost'] ?? null) ? (float) $snapshot['credits_cost'] : 0.0,
                ],
            );
        }

        if (in_array($edge, ['task.fail', 'task.timeout'], true)) {
            $error = is_string($payload['error'] ?? null) ? $payload['error'] : 'failed';
            RuntimeOwnerAdmission::resolveCollaborator($this->events, AiTaskEvents::class)->publish(
                class: AiTaskFailed::class,
                payload: [
                    'task_id' => $taskId,
                    'agent_code' => $agentCode,
                    'failure_kind' => $this->failureKind(error: $error),
                ],
            );
        }

        $terminal = match ($edge) {
            'task.complete' => 'completed',
            'task.fail', 'task.timeout' => 'failed',
            'task.reject' => 'rejected',
            'task.cancel' => 'cancelled',
            default => null,
        };
        if ($terminal !== null) {
            RuntimeOwnerAdmission::resolveCollaborator($this->events, AiTaskEvents::class)->publish(
                class: RunCompleted::class,
                payload: [
                    'task_id' => $taskId,
                    'agent_code' => $agentCode,
                    'status' => $terminal,
                    'subject_type' => $snapshot['subject_type'] ?? null,
                    'subject_id' => $snapshot['subject_id'] ?? null,
                    'school_id' => $snapshot['school_id'] ?? null,
                ],
            );
        }
    }

    private function failureKind(string $error): string
    {
        if ($error === 'timeout') {
            return 'timeout';
        }

        if (str_contains(strtolower($error), 'configured') || str_contains(strtolower($error), 'driver')) {
            return 'configuration';
        }

        return $error === 'failed' ? 'unknown' : 'provider';
    }

    /** @param array<string, mixed> $snapshot */
    private function stringField(array $snapshot, string $field): string
    {
        $value = $snapshot[$field] ?? null;
        if (! is_string($value) || $value === '') {
            throw new LogicException("Ai task snapshot field [{$field}] must be a non-empty string.");
        }

        return $value;
    }
}
