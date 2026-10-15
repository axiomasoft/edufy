<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CreditLedger;
use AiCore\Application\Ports\Commerce\CreditReservations;
use AiCore\Application\Profile\SerializePersonalArtifacts;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Events\AiTaskAwaitingConfirmation;
use AiCore\Domain\Events\AiTaskCompleted;
use AiCore\Domain\Events\AiTaskFailed;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use AiCore\Infrastructure\Persistence\AiTaskWriteGuard;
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
        OwnerAdmission::resolve($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: true, operation: 'create');

        OwnerAdmission::require('ai.application.run.aitaskrunwriter.create');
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
        $this->insertSlot(taskId: $taskId, payload: $payload);

        return $taskId;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $output
     */
    public function writePayload(string $taskId, array $input, ?array $output): void
    {
        OwnerAdmission::resolve($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: true, operation: 'payload');
        $now = now();

        OwnerAdmission::require('ai.application.run.aitaskrunwriter.writePayload');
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
        OwnerAdmission::require('ai.application.run.aitaskrunwriter.writeOutput');
        OwnerAdmission::resolve($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: false, operation: 'payload');
        $task = AiTask::query()->findOrFail($taskId);
        app(RunPaymentGuard::class)->assertCaptured($task);
        if ($task->student_id !== null && in_array($task->agent_code, ['lesson_summary', 'recommendations'], true)) {
            // Serialize AI mutations locally and recheck current owner consent; no cross-owner lock is held.
            app(SerializePersonalArtifacts::class)->synchronized(studentId: $task->student_id, operation: function () use ($task): void {
                app(ConsentRevocationHandler::class)->assertProfileUpdatesAllowed(
                    studentId: $task->student_id, schoolId: $task->school_id);
            });
        }
        $updated = DB::table('ai_task_payloads')
            ->where('ai_task_id', $taskId)
            ->orderByDesc('created_at')
            ->limit(1)
            ->update(['output' => json_encode($output, JSON_THROW_ON_ERROR)]);

        if ($updated !== 1) {
            throw new LogicException('Ai task payload row is required before writing output.');
        }
    }

    public function recordMetering(string $taskId, string $model, int $tokensIn, int $tokensOut, int $latencyMs): void
    {
        OwnerAdmission::resolve($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: false, operation: 'meter');
        OwnerAdmission::require('ai.application.run.aitaskrunwriter.recordMetering');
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
        OwnerAdmission::require('ai.application.run.aitaskrunwriter.transitionAction');
        OwnerAdmission::resolve($this->writes, AiTaskWriteGuard::class)->assertAllowed(insert: false, operation: 'transition');
        $taskId = $this->stringField($snapshot, 'id');
        $agentCode = $this->stringField($snapshot, 'agent_code');
        if (in_array($edge, ['task.cancel', 'task.fail', 'task.timeout', 'task.reject'], true) && is_string($snapshot['reservation_id'] ?? null)) {
            $payment = AiRunIntent::query()->where('ai_run_intents.school_id', $snapshot['school_id'])->where('task_id', $taskId)->first();
            if ($payment?->settlement_action === 'capture' && ($payment->state !== 'captured'
                || in_array($snapshot['status'] ?? null, [AiTaskStatus::Queued, AiTaskStatus::Running, 'queued', 'running'], true))) {
                throw new LogicException('Capture outcome must be reconciled before terminating the task.');
            }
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
            $this->consumeCreditsOnComplete(taskId: $taskId, snapshot: $snapshot, payload: $payload);
        }

        if (is_string($snapshot['credit_account_id'] ?? null) && ! is_string($snapshot['reservation_id'] ?? null)
            && in_array($edge, ['task.complete', 'task.fail', 'task.timeout', 'task.cancel', 'task.reject'], true)) {
            app(CreditReservations::class)->release(taskId: $taskId);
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
            OwnerAdmission::resolve($this->events, AiTaskEvents::class)->publish(
                class: AiTaskAwaitingConfirmation::class,
                payload: $eventPayload,
                actor: is_string($payload['confirmed_by'] ?? null)
                    ? ['type' => 'user', 'id' => $payload['confirmed_by']]
                    : ['type' => 'system', 'id' => null],
            );
        }

        if ($edge === 'task.complete') {
            OwnerAdmission::resolve($this->events, AiTaskEvents::class)->publish(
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
            OwnerAdmission::resolve($this->events, AiTaskEvents::class)->publish(
                class: AiTaskFailed::class,
                payload: [
                    'task_id' => $taskId,
                    'agent_code' => $agentCode,
                    'failure_kind' => $this->failureKind(error: $error),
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

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function consumeCreditsOnComplete(string $taskId, array $snapshot, array $payload): void
    {
        OwnerAdmission::require('ai.application.run.aitaskrunwriter.consumeCreditsOnComplete');
        $task = AiTask::query()->findOrFail($taskId);
        app(RunPaymentGuard::class)->assertCaptured($task);
        if ($task->reservation_id !== null) {
            return;
        }

        $creditsCost = is_numeric($snapshot['credits_cost'] ?? null) ? (float) $snapshot['credits_cost'] : 0.0;
        $creditAccountId = is_string($snapshot['credit_account_id'] ?? null) ? $snapshot['credit_account_id'] : null;

        if ($creditsCost <= 0 || $creditAccountId === null) {
            return;
        }

        app(CreditLedger::class)->consume(
            accountId: $creditAccountId,
            amount: number_format($creditsCost, 4, '.', ''),
            referenceType: (new AiTask)->getMorphClass(),
            referenceId: $taskId,
            actorId: is_string($payload['confirmed_by'] ?? null) ? $payload['confirmed_by'] : null,
        );

    }

    /** @param array<string, mixed> $payload */
    private function insertSlot(string $taskId, array $payload): void
    {
        $estimate = is_numeric($payload['estimate'] ?? null) ? number_format((float) $payload['estimate'], 4, '.', '') : '0.0000';
        $creditAccountId = is_string($payload['credit_account_id'] ?? null) ? $payload['credit_account_id'] : null;

        if (bccomp($estimate, '0', 4) <= 0 || $creditAccountId === null) {
            return;
        }

        OwnerAdmission::require('ai.application.run.aitaskrunwriter.insertSlot');
        DB::table('ai_task_slots')->insert([
            'task_id' => $taskId,
            'agent_code' => $payload['agent_code'],
            'subject_type' => $payload['subject_type'],
            'subject_id' => $payload['subject_id'],
            'credit_account_id' => $creditAccountId,
            'initiated_by' => $payload['initiated_by'] ?? null,
            'estimate' => $estimate,
            'started_at' => now(),
            'contour' => is_string($payload['contour'] ?? null) ? $payload['contour'] : null,
        ]);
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
