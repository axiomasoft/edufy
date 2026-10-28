<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Contracts\LlmPort;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/** One provider attempt per durable execution. A crash or lost reply requires reconciliation, never blind replay. */
final readonly class ExecuteRunExecution
{
    public const STALE_SECONDS = 300;

    public function __construct(private LlmPort $llm, private StateMachinePort $machines, private SettleRunExecution $settlement) {}

    public function execute(string $schoolId, string $executionId): void
    {
        app()->runningInConsole() || throw new LogicException('LLM execution is worker-only.');
        $this->outsideLocalTransaction() || throw new LogicException('LLM execution must start outside a transaction.');
        TenantKey::assertColumn(app(TenantContext::class), $schoolId);
        $scoped = static fn () => AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereKey($executionId);
        $candidate = $scoped()->firstOrFail();
        $observedTask = null;
        $pendingIntent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('task_id', $candidate->task_id)->first();
        if ($candidate->state === AiRunExecution::QUEUED && $pendingIntent?->settlement_action !== 'release' && $pendingIntent?->reason !== 'operator_needed') {
            $observedTask = AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($candidate->task_id)->firstOrFail();
            app(RunDataAdmission::class)->observe($schoolId, $observedTask->student_id, $observedTask->agent_code);
            if (! app(EntitlementPort::class)->isAgentEnabled($schoolId, $observedTask->agent_code)) {
                throw ValidationException::withMessages(['agent_code' => ['Current grant is required before provider dispatch.']]);
            }
        }
        [$execution, $settlementAction] = DB::transaction(function () use ($scoped, $schoolId, $observedTask): array {
            $row = $scoped()->lockForUpdate()->firstOrFail();
            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('task_id', $row->task_id)->first();
            if ($intent?->reason === 'operator_needed') {
                return [null, null];
            }
            if ($row->state === AiRunExecution::QUEUED && $intent?->settlement_action === null && $intent?->lease_expires_at?->isPast()) {
                AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->whereNull('settlement_action')
                    ->update(['reason' => 'operator_needed', 'reconcile_enabled' => false, 'reconcile_error' => 'lease_expired_before_dispatch', 'updated_at' => now()]);

                return [null, null];
            }
            if (in_array($row->state, [AiRunExecution::QUEUED, AiRunExecution::READY], true)
                && AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('task_id', $row->task_id)->where('settlement_action', 'release')->exists()) {
                return [$row, 'release'];
            }
            if ($row->state !== AiRunExecution::QUEUED) {
                if ($row->state === AiRunExecution::READY) {
                    return [$row, 'capture'];
                }
                if ($row->state === AiRunExecution::RUNNING && $row->started_at->lte(now()->subSeconds(self::STALE_SECONDS))
                    && ! MaintainRunLeases::withinWindow($row, $intent)) {
                    $scoped()->update(['state' => AiRunExecution::UNCERTAIN, 'reason' => 'worker_lost_operator_needed', 'updated_at' => now()]);
                }

                return [null, null];
            }
            $task = AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($row->task_id)->lockForUpdate()->firstOrFail();
            if ($observedTask === null || $observedTask->id !== $task->id
                || $observedTask->student_id !== $task->student_id || $observedTask->agent_code !== $task->agent_code
                || $observedTask->operation_id !== $task->operation_id || $observedTask->request_hash !== $task->request_hash) {
                throw new LogicException('Provider admission no longer matches the locked task.');
            }
            if ((bccomp($task->credits_cost, '0', 4) > 0 || $task->reservation_id !== null || $task->credit_account_id !== null)
                && ($task->credit_account_id !== null || $intent?->state !== AiRunIntent::RESERVED
                    || $task->reservation_id === null || $task->reservation_id !== $intent?->reservation_id)) {
                $scoped()->update(['state' => AiRunExecution::UNCERTAIN, 'reason' => 'payment_not_reserved_operator_needed', 'updated_at' => now()]);

                return [null, null];
            }
            if ($task->status !== AiTaskStatus::Queued) {
                $scoped()->update(['state' => AiRunExecution::UNCERTAIN, 'reason' => 'task_not_queued_operator_needed', 'updated_at' => now()]);

                return [null, null];
            }
            $this->machines->fire(edge: 'task.start', subjectType: 'ai_task', subjectId: $row->task_id, actorId: $task->initiated_by);
            $scoped()->update(['state' => AiRunExecution::RUNNING, 'started_at' => now(), 'updated_at' => now()]);
            if ($intent !== null) {
                AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->update([
                    'lease_maintenance' => json_encode(['outcome' => 'idle', 'attempts' => 0, 'recoveries' => 0, 'token' => null,
                        'after' => now()->toIso8601String()], JSON_THROW_ON_ERROR), 'updated_at' => now(),
                ]);
            }

            return [$row, null];
        });
        if ($execution === null) {
            return;
        }
        if ($settlementAction !== null) {
            $this->settlement->execute($schoolId, $executionId, $settlementAction);

            return;
        }

        try {
            // Stable key is supplied for providers supporting idempotency; this worker does not assume support.
            $result = $this->llm->complete(prompt: $execution->prompt, options: [
                'agent_code' => $execution->agent_code, 'idempotency_key' => $execution->id, 'max_tokens' => 4096,
            ]);
            strlen($result->text) <= 1048576 || throw new LogicException('LLM response exceeds 1 MiB.');
            $decoded = json_decode($result->text, true, flags: JSON_THROW_ON_ERROR);
            is_array($decoded) || throw new LogicException('LLM output must decode to an array.');
            min($result->tokensIn, $result->tokensOut, $result->latencyMs) >= 0 || throw new LogicException('Invalid provider metering.');
            $result->tokensOut <= 4096 || throw new LogicException('Provider exceeded the output token budget.');
            // The response and metering commit together; task payload/output remains hidden until U4 capture.
            DB::transaction(function () use ($scoped, $schoolId, $result): void {
                $row = $scoped()->lockForUpdate()->firstOrFail();
                if (! in_array($row->state, [AiRunExecution::RUNNING, AiRunExecution::UNCERTAIN], true)) {
                    return;
                }
                AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($row->task_id)->lockForUpdate()->firstOrFail();
                $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('task_id', $row->task_id)->lockForUpdate()->first();
                // Only the original, still running call can reach this response path. Lease expiry is not a
                // provider outcome; a confirmed late result can settle the retained obligation without renewal.
                if ($intent?->reason === 'operator_needed' && $intent->settlement_action === null
                    && in_array($intent->reconcile_error, ['lease_expired_in_flight', 'lease_worker_deadline', 'lease_renewal_budget', 'lease_recovery_budget', 'provider_outcome_unknown'], true)) {
                    AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)
                        ->update(['reason' => null, 'reconcile_enabled' => true, 'reconcile_error' => null, 'updated_at' => now()]);
                }
                $scoped()->update(['state' => AiRunExecution::READY, 'reason' => null, 'updated_at' => now(),
                    'result' => json_encode(get_object_vars($result), JSON_THROW_ON_ERROR)]);
            });
        } catch (Throwable) {
            // Exception text may contain provider credentials or prompt data; persist only a fixed reason.
            $scoped()->where('state', AiRunExecution::RUNNING)->update([
                'state' => AiRunExecution::UNCERTAIN, 'reason' => 'provider_outcome_unknown', 'updated_at' => now(),
            ]);

            return;
        }
        $this->settlement->execute($schoolId, $executionId);
    }

    /** Harness wrapper level lives in edufy.wire.transaction_baseline; without that binding the threshold stays 0. */
    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }
}
