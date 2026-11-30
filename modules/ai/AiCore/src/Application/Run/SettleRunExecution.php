<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Contracts\PersonalArtifactWriter;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ControLLM\Contracts\Compat\Agelto\AgeltoOperationPurpose;
use ControLLM\Contracts\Data\AttemptBinding;
use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\VerifiedReceipt;
use ControLLM\Ledger\ReleaseCallCommand;
use ControLLM\Ledger\ReservationCoordinator;
use ControLLM\Ledger\SettleCallCommand;
use ControLLM\Receipts\ReceiptStore;
use AiCore\Infrastructure\ControLLM\RateCardAdminService;
use AiCore\Infrastructure\ControLLM\ProviderReceiptAttestor;
use LogicException;
use Throwable;

/** Persist the decision before IO. An unknown reply never authorizes output or the opposite settlement. */
final readonly class SettleRunExecution
{
    public function __construct(private CommerceReservations $commerce, private StateMachinePort $machines, private AiTaskRunWriter $writer) {}

    public function execute(string $schoolId, string $executionId, string $action = 'capture'): void
    {
        DB::transactionLevel() === 0 || throw new LogicException('Settlement must run outside a transaction.');
        TenantKey::assertColumn(app(TenantContext::class), $schoolId);
        in_array($action, ['capture', 'release'], true) || throw new LogicException('Invalid settlement action.');
        try {
            $this->attempt($schoolId, $executionId, $action);
        } catch (Throwable $exception) {
            $this->recordLocalFailure($schoolId, $executionId);
            throw $exception;
        }
    }

    public function metered(AiRunIntent $intent, string $action): ReservationAnswer
    {
        $coordinator = app(ReservationCoordinator::class);
        if ($action === 'release') {
            $record = $coordinator->release(new ReleaseCallCommand($intent->id));
        } else {
            $execution = AiRunExecution::query()->where('school_id', $intent->school_id)->where('task_id', $intent->task_id)->firstOrFail();
            $receipt = $this->receipt($intent, $execution) ?? throw new LogicException('Missing confirmed provider receipt.');
            $record = $coordinator->settle(new SettleCallCommand($intent->id, receipt: $receipt));
        }
        if (($action === 'release' && $record->state !== 'released') || ($action === 'capture' && ! in_array($record->state, ['settled','reconciled_overdraft'], true))) {
            return ReservationAnswer::unknown('settlement_pending');
        }
        return ReservationAnswer::settled($action === 'release' ? 'released' : 'captured', $intent->reservation_id);
    }

    public function receipt(AiRunIntent $intent, AiRunExecution $execution, ?string $pinned = null): ?VerifiedReceipt
    {
        $plan = json_decode($intent->controllm_plan, true, flags: JSON_THROW_ON_ERROR);
        $card = RateCardAdminService::snapshot($plan['signed']);
        $stored = json_decode($execution->provider_receipt ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $binding = new AttemptBinding(physicalCallId: $plan['physical_call_id'], logicalRequestId: $intent->operation_id,
            reservationId: $intent->reservation_id, dispatchFence: $execution->dispatch_fence);
        $receipt = app(ReceiptStore::class)->inspect($binding, $pinned ?? $stored['digest'] ?? null, 'dispatch:'.$execution->id,
            AgeltoOperationPurpose::Generate, new ModelSpec($card->entry->provider, $card->entry->model, billingMode: $card->entry->billingMode));
        if ($receipt !== null && (! $receipt->receipt->usageVerified || $receipt->receipt->usage?->hasUnknownCounters() !== false)) {
            return null;
        }
        if ($receipt !== null && $stored === []) {
            // A worker can die after the durable receipt write but before its local SQL update.
            $usage = $receipt->receipt->usage ?? throw new LogicException('Missing provider usage.');
            $breakdown = array_diff_key($usage->toArray(), array_flip(['schema_version', 'unknown', 'usage_confirmed', 'usage_digest', 'attribution']));
            $store = app(ReceiptStore::class);
            $envelope = $store->inspect(config('controllm.receipts_path').'/'.$binding->physicalCallId.'.json', $receipt->pinnedReceiptSha256);
            $raw = json_decode($envelope, true, flags: JSON_THROW_ON_ERROR)['body'];
            $proof = app(ProviderReceiptAttestor::class)->attest('provider:'.$card->entry->provider.':'.$binding->physicalCallId,
                $raw, $execution->provider_attempt, $intent->reservation_id, $execution->dispatch_fence, $breakdown);
            AiRunExecution::query()->where('school_id', $intent->school_id)->whereKey($execution->id)->whereNull('provider_receipt')
                ->update(['provider_receipt' => json_encode(['proof' => $proof, 'breakdown' => $breakdown, 'digest' => $receipt->pinnedReceiptSha256], JSON_THROW_ON_ERROR)]);
        }
        return $receipt;
    }

    private function attempt(string $schoolId, string $executionId, string $action): void
    {
        [$intent, $send] = $this->localTransaction($schoolId, $executionId, $action, function () use ($schoolId, $executionId, $action): array {
            [$execution, $task, $intent] = $this->locked($schoolId, $executionId);
            if ($intent === null) {
                bccomp($task->credits_cost, '0', 4) <= 0 || throw new LogicException('Paid execution has no intent.');
                $this->finish($execution, $task, $action);

                return [null, false];
            }
            if (! RunIntentBinding::matchesExecution($execution, $task, $intent)) {
                AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->update([
                    'reason' => 'operator_needed', 'reconcile_enabled' => false,
                    'reconcile_error' => 'settlement_binding_mismatch', 'updated_at' => now(),
                ]);

                return [$intent, false];
            }
            if ($intent->reason === 'operator_needed' || ($intent->reconcile_error === 'local_finalization_failed' && $intent->reconcile_after?->isFuture())) {
                return [$intent, false];
            }
            if ($intent->settlement_action !== null) {
                $intent->settlement_action === $action || throw new LogicException('Settlement action already selected; reconcile before changing it.');
                if ($intent->settlement_outcome === 'confirmed') {
                    $this->finish($execution, $task, $action);
                } else {
                    // Rotate undecided rows behind newer work without retrying remote IO (reconcile is U5).
                    AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereKey($executionId)->update(['updated_at' => now()]);
                }

                return [$intent, false];
            }
            $intent->state === AiRunIntent::RESERVED || throw new LogicException('Settlement requires a reservation.');
            if ($action === 'capture') {
                $execution->state === AiRunExecution::READY && $task->status === AiTaskStatus::Running
                    || throw new LogicException('Capture requires a known provider result and a running task.');
            } else {
                in_array($execution->state, [AiRunExecution::QUEUED, AiRunExecution::READY], true)
                    || throw new LogicException('Cannot release while the provider outcome is uncertain.');
                in_array($task->status, [AiTaskStatus::Queued, AiTaskStatus::Running, AiTaskStatus::Cancelled], true)
                    || throw new LogicException('Task cannot be released.');
            }
            $op = (string) Str::uuid7();
            AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->update([
                'settlement_action' => $action, 'settlement_operation_id' => $op, 'settlement_outcome' => 'pending', 'reason' => null, 'updated_at' => now(),
            ]);
            $intent->settlement_operation_id = $op;

            return [$intent, true];
        });
        if (! $send) {
            return;
        }

        try {
            $answer = $intent->controllm_plan !== null ? $this->metered($intent, $action) : ($action === 'capture'
                ? $this->commerce->capture($intent->settlement_operation_id, $intent->reservation_id, $intent->amount_minor)
                : $this->commerce->release($intent->settlement_operation_id, $intent->reservation_id));
        } catch (Throwable) {
            $answer = ReservationAnswer::unknown('transport_outcome_unknown');
        }
        DB::transaction(function () use ($schoolId, $executionId, $action, $answer): void {
            [$execution, $task, $intent] = $this->locked($schoolId, $executionId);
            if ($intent->settlement_outcome !== 'pending') {
                return;
            }
            $expected = $action === 'capture' ? 'captured' : 'released';
            $confirmed = $answer->outcome === $expected && $answer->reservationId === $intent->reservation_id;
            AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->update([
                'state' => $confirmed ? $expected : $intent->state,
                'settlement_outcome' => $confirmed ? 'confirmed' : ($answer->outcome === 'rejected' ? 'rejected' : 'unknown'),
                'reason' => $confirmed ? null : ($answer->reason ?? 'settlement_outcome_unknown'), 'updated_at' => now(),
            ]);
        });
        // Capture confirmation is durable even if local finalization crashes. A replay only redoes local work.
        $this->attempt($schoolId, $executionId, $action);
    }

    /** Observe current facts before local finalization locks; the locked path still rechecks all settlement state. */
    private function localTransaction(string $schoolId, string $executionId, string $action, callable $operation): array
    {
        $transaction = static fn (): array => DB::transaction($operation);
        if ($action === 'capture') {
            $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereKey($executionId)->firstOrFail();
            $task = AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($execution->task_id)->firstOrFail();
            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('task_id', $task->id)->first();
            if ($execution->state === AiRunExecution::READY && $task->status === AiTaskStatus::Running
                && $task->student_id !== null && in_array($task->agent_code, ['lesson_summary', 'recommendations'], true)
                && ($intent === null || $intent->settlement_outcome === 'confirmed')
                && ($intent === null || RunIntentBinding::matchesExecution($execution, $task, $intent))
                && $intent?->reason !== 'operator_needed'
                && ! ($intent?->reconcile_error === 'local_finalization_failed' && $intent->reconcile_after?->isFuture())) {
                return app(PersonalArtifactWriter::class)->write($task->student_id, $task->school_id, $transaction);
            }
        }

        return $transaction();
    }

    private function recordLocalFailure(string $schoolId, string $executionId): void
    {
        DB::transaction(function () use ($schoolId, $executionId): void {
            [$execution, $task, $intent] = $this->locked($schoolId, $executionId);
            if ($intent?->settlement_outcome !== 'confirmed' || $intent->reason === 'operator_needed') {
                return;
            }
            if (in_array($execution->state, [AiRunExecution::PUBLISHED, AiRunExecution::RELEASED], true)) {
                // The local commit may have succeeded even when its acknowledgment/observer failed.
                $this->clearLocalFailure($task);

                return;
            }
            $attempt = min(ReconcileRunPayments::MAX_ATTEMPTS, $intent->reconcile_attempts + 1);
            AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->update([
                'reconcile_attempts' => $attempt, 'reconcile_enabled' => $attempt < ReconcileRunPayments::MAX_ATTEMPTS, 'reconcile_error' => 'local_finalization_failed',
                'reason' => $attempt >= ReconcileRunPayments::MAX_ATTEMPTS ? 'operator_needed' : null,
                'reconcile_after' => now()->addSeconds(min(900, 60 * (2 ** ($attempt - 1)))), 'updated_at' => now(),
            ]);
        });
    }

    /** @return array{AiRunExecution, AiTask, ?AiRunIntent} */
    private function locked(string $schoolId, string $executionId): array
    {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereKey($executionId)->lockForUpdate()->firstOrFail();
        $task = AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($execution->task_id)->lockForUpdate()->firstOrFail();
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('task_id', $task->id)->lockForUpdate()->first();

        return [$execution, $task, $intent];
    }

    private function finish(AiRunExecution $execution, AiTask $task, string $action): void
    {
        if ($action === 'release') {
            if (in_array($task->status, [AiTaskStatus::Queued, AiTaskStatus::Running], true)) {
                $this->machines->fire(edge: 'task.cancel', subjectType: 'ai_task', subjectId: $task->id, actorId: $task->initiated_by);
            }
            AiRunExecution::query()->where('ai_run_executions.school_id', $task->school_id)->whereKey($execution->id)
                ->update(['state' => AiRunExecution::RELEASED, 'updated_at' => now()]);
            $this->clearLocalFailure($task);

            return;
        }
        if (in_array($task->status, [AiTaskStatus::AwaitingConfirmation, AiTaskStatus::Confirmed, AiTaskStatus::Completed, AiTaskStatus::Rejected], true)) {
            // Also retire retry markers left by an older worker after a successful final commit.
            $this->clearLocalFailure($task);

            return;
        }
        $execution->state === AiRunExecution::READY && $task->status === AiTaskStatus::Running
            || throw new LogicException('Only a ready execution can publish its result.');
        $result = $execution->result;
        $output = json_decode($result['text'], true, flags: JSON_THROW_ON_ERROR);
        $this->writer->recordMetering($task->id, $result['model'], $result['tokensIn'], $result['tokensOut'], $result['latencyMs']);
        $this->writer->writeOutput($task->id, $output);
        if ($task->confirm_required) {
            $this->machines->fire(edge: 'task.await_confirmation', subjectType: 'ai_task', subjectId: $task->id, actorId: $task->initiated_by, payload: ['output' => $output]);
        } else {
            $this->machines->fire(edge: 'task.complete', subjectType: 'ai_task', subjectId: $task->id, actorId: $task->initiated_by);
        }
        AiRunExecution::query()->where('ai_run_executions.school_id', $task->school_id)->whereKey($execution->id)
            ->update(['state' => AiRunExecution::PUBLISHED, 'updated_at' => now()]);
        $this->clearLocalFailure($task);
    }

    private function clearLocalFailure(AiTask $task): void
    {
        AiRunIntent::query()->where('ai_run_intents.school_id', $task->school_id)->where('task_id', $task->id)
            ->where('settlement_outcome', 'confirmed')->update(['reconcile_enabled' => false, 'reconcile_error' => null, 'reconcile_after' => now(), 'updated_at' => now()]);
    }
}
