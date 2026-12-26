<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Cost\LeafCostLedgerService;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Ports\ControLLM\MeteredQuotaDebitPort;
use AiCore\Application\Ports\ControLLM\RateCardSnapshotDecoder;
use AiCore\Application\Ports\ControLLM\ReceiptAttestorPort;
use AiCore\Application\Ports\ControLLM\ReceiptStorePort;
use AiCore\Application\Ports\ControLLM\ReleaseCallCommand;
use AiCore\Application\Ports\ControLLM\ReservationCoordinatorPort;
use AiCore\Application\Ports\ControLLM\SettleCallCommand;
use AiCore\Application\Ports\ControLLM\VerifiedReceipt;
use AiCore\Contracts\PersonalArtifactWriter;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use ControLlm\Application\Metering\DualValuationCalculator;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Enums\OperationPurpose;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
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
        ReserveRunIntent::assertProtocol($intent, 'v2');
        in_array($action, ['capture', 'release'], true) || throw new LogicException('Invalid settlement action.');
        $execution = $intent->task_id === null ? null : AiRunExecution::query()->where('ai_run_executions.school_id', $intent->school_id)
            ->where('task_id', $intent->task_id)->firstOrFail();
        if ($action === 'release' && $execution?->attempt_dispatched) {
            return $this->releaseRejectedOutput($intent, $execution);
        }
        $coordinator = app(ReservationCoordinatorPort::class);
        if ($action === 'release') {
            $record = $coordinator->release(new ReleaseCallCommand($intent->id));
        } else {
            if ($intent->state !== 'authorized' || $intent->settlement_action !== 'capture'
                || $execution?->state !== AiRunExecution::READY || self::policyAction($execution) !== 'capture'
                || $intent->settlement_operation_id !== $execution->id) {
                throw new LogicException('Capture requires approved output for the admitted run.');
            }
            $receipt = $this->receipt($intent, $execution) ?? throw new LogicException('Missing confirmed provider receipt.');
            $record = $coordinator->settle(new SettleCallCommand($intent->id, receipt: $receipt));
        }
        if (($action === 'release' && $record->state !== 'released') || ($action === 'capture' && $record->state !== 'settled')) {
            return ReservationAnswer::unknown('settlement_pending');
        }

        return ReservationAnswer::settled($action === 'release' ? 'released' : 'captured', $intent->reservation_id);
    }

    private function releaseRejectedOutput(AiRunIntent $intent, AiRunExecution $execution): ReservationAnswer
    {
        if ($execution->state !== AiRunExecution::READY || self::policyAction($execution) !== 'release'
            || $intent->settlement_action !== 'release' || $intent->settlement_operation_id !== $execution->id
            || $execution->provider_reservation_id !== $intent->reservation_id || ! $execution->provider_attempt) {
            throw new LogicException('Missing policy rejection for this dispatch.');
        }
        $prefix = 'edufy:policy_rejected:v1:';
        $key = base64_decode((string) config('aicore.receipt_signing_secret'), true);
        if (strlen($key ?: '') !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new LogicException('Missing policy attestation key.');
        }
        try {
            $message = json_encode([$prefix, $intent->reservation_id, $execution->provider_attempt,
                $execution->dispatch_fence, $execution->dispatch_state_version], JSON_THROW_ON_ERROR);
            $ref = $prefix.base64_encode(sodium_crypto_sign_detached($message, $key));
        } finally {
            sodium_memzero($key);
        }
        $reply = app(MeteredQuotaDebitPort::class)->releaseV2($execution->id, [
            'reservation_id' => $intent->reservation_id, 'attempt' => $execution->provider_attempt,
            'state_version' => $execution->dispatch_state_version, 'fence' => $execution->dispatch_fence, 'no_effect_ref' => $ref,
        ]);
        $result = $reply->data['result'] ?? [];

        return $reply->ok() && ! $reply->pending() && ($result['state'] ?? null) === 'released'
            && ($result['reservation_id'] ?? null) === $intent->reservation_id
            ? ReservationAnswer::settled('released', $intent->reservation_id)
            : ReservationAnswer::unknown('policy_release_pending');
    }

    public function receipt(AiRunIntent $intent, AiRunExecution $execution, ?string $pinned = null): ?VerifiedReceipt
    {
        ReserveRunIntent::assertProtocol($intent, 'v2');
        if ($intent->task_id !== $execution->task_id || $intent->school_id !== $execution->school_id) {
            throw new LogicException('Provider receipt belongs to a different run.');
        }
        $plan = json_decode($intent->controllm_plan, true, flags: JSON_THROW_ON_ERROR);
        $card = RateCardSnapshotDecoder::snapshot($plan['signed']);
        $stored = json_decode($execution->provider_receipt ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $binding = new AttemptBinding(physicalCallId: $plan['physical_call_id'], logicalRequestId: $intent->operation_id,
            reservationId: $intent->reservation_id, dispatchFence: $execution->dispatch_fence);
        $receipt = app(ReceiptStorePort::class)->inspect($binding, $pinned ?? $stored['digest'] ?? null, 'dispatch:'.$execution->id,
            OperationPurpose::Generate, new ModelSpec($card->entry->provider, $card->entry->model, billingMode: $card->entry->billingMode));
        if ($receipt !== null && (! $receipt->receipt->usageVerified || $receipt->receipt->usage?->hasUnknownCounters() !== false)) {
            $receipt = null;
        }
        if ($receipt !== null && $stored === []) {
            // A worker can die after the durable receipt write but before its local SQL update.
            $usage = $receipt->receipt->usage ?? throw new LogicException('Missing provider usage.');
            $breakdown = array_diff_key($usage->toArray(), array_flip(['schema_version', 'unknown', 'usage_confirmed', 'usage_digest', 'attribution']));
            $store = app(ReceiptStorePort::class);
            $envelope = $store->inspect(config('aicore.controllm.receipts_path').'/'.$binding->physicalCallId.'.json', $receipt->pinnedReceiptSha256);
            $raw = json_decode($envelope, true, flags: JSON_THROW_ON_ERROR)['body'];
            $proof = app(ReceiptAttestorPort::class)->attest('provider:'.$card->entry->provider.':'.$binding->physicalCallId,
                $raw, $execution->provider_attempt, $intent->reservation_id, $execution->dispatch_fence, $breakdown);
            AiRunExecution::query()->where('ai_run_executions.school_id', $intent->school_id)->whereKey($execution->id)->whereNull('provider_receipt')
                ->update(['provider_receipt' => json_encode(['proof' => $proof, 'breakdown' => $breakdown, 'digest' => $receipt->pinnedReceiptSha256], JSON_THROW_ON_ERROR)]);
        }
        if ($receipt !== null) {
            $actual = (new DualValuationCalculator)
                ->evaluate($card, $receipt->receipt->usage, $card->creditPolicy)->billableCreditsMinor;
            if ($actual === null) {
                throw new LogicException('Unpriced provider receipt.');
            }
            $adjustment = self::trueUpAmounts($intent->amount_minor, $actual);
            if ($intent->settlement_basis === 'conservative_timeout' || $adjustment['absorbed_minor'] !== '0') {
                $facts = ['run_id' => $execution->id, 'late_basis' => 'metered'] + $adjustment;
                AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id)
                    ->where('intent_version', $intent->intent_version)->whereNull('true_up->refund_key')->update([
                        'true_up' => json_encode($facts, JSON_THROW_ON_ERROR), 'true_up_due_at' => now(),
                    ]);
            }
            // The coordinator would send the excess as a second debit. Hold it locally instead.
            if ($adjustment['absorbed_minor'] !== '0') {
                throw new LogicException('Provider usage exceeds the authorized ceiling.');
            }
        }

        return $receipt;
    }

    /** @return array{refund_minor:string,absorbed_minor:string} */
    public static function trueUpAmounts(int $ceiling, string $actual): array
    {
        if ($ceiling < 0 || ! ctype_digit($actual)) {
            throw new LogicException('Invalid credit amount.');
        }
        $excess = bccomp($actual, (string) $ceiling, 0) > 0;

        return [
            'refund_minor' => $excess ? '0' : bcsub((string) $ceiling, $actual, 0),
            'absorbed_minor' => $excess ? bcsub($actual, (string) $ceiling, 0) : '0',
        ];
    }

    private static function policyAction(AiRunExecution $execution): string
    {
        $output = json_decode($execution->result['text'], true, flags: JSON_THROW_ON_ERROR);

        return (new SocraticOutputGuard)->guard($output)['hit'] ? 'release' : 'capture';
    }

    /** Called under the execution lock by both the initial worker and recovery. */
    public function decideReady(AiRunExecution $execution): string
    {
        if ($execution->state !== AiRunExecution::READY) {
            throw new LogicException('A policy decision requires a ready result.');
        }
        if (self::policyAction($execution) === 'capture') {
            return 'capture';
        }
        $scope = 'school:'.$execution->school_id;
        $attempt = $execution->physical_call_id ?? $execution->id;
        if (! DB::table('cllm_cost_leaf_events')->where(['tenant_scope' => $scope, 'run_id' => $execution->id,
            'attempt_id' => $attempt])->exists()) {
            app(LeafCostLedgerService::class)->record($scope, $execution->id, $attempt, null, [
                'provider' => config('aicore.llm.driver'), 'provider_leaf_id' => 'unknown:'.$attempt,
                'source_channel' => 'unbilled_provider_cost', 'kind' => 'unknown_placeholder', 'cost_minor' => null,
            ]);
        }

        return 'release';
    }

    private function authorize(AiRunIntent $intent, string $runId): void
    {
        $claimed = AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id)
            ->where('state', AiRunIntent::RESERVED)->whereNull('settlement_action')->update([
                'state' => 'authorized', 'settlement_action' => 'capture', 'settlement_operation_id' => $runId,
                'settlement_outcome' => 'pending', 'reason' => null, 'updated_at' => now(),
                'reconcile_enabled' => true,
                'reconcile_after' => now()->addSeconds(ReconcileRunPayments::STALE_SECONDS),
            ]);
        $claimed === 1 || throw new LogicException('Capture authorization already selected.');
    }

    public function confirmMetered(AiRunIntent $intent, ReservationAnswer $answer): bool
    {
        if (DB::transactionLevel() === 0 || $answer->outcome !== 'captured' || $answer->reservationId !== $intent->reservation_id) {
            throw new LogicException('Missing owner capture confirmation.');
        }

        return $this->captureOnce($intent, $intent->settlement_operation_id, 'metered');
    }

    /** The only transition into captured. Both paths contend on the same authorized row. */
    private function captureOnce(AiRunIntent $intent, string $runId, string $basis): bool
    {
        $timeout = match ($basis) {
            'conservative_timeout' => true,
            'metered' => false,
        };
        $rows = AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id)
            ->where('settlement_operation_id', $runId)->where('settlement_action', 'capture');
        $updated = (clone $rows)->where('state', 'authorized')->update([
            'state' => 'captured', 'settlement_basis' => $basis,
            'settlement_outcome' => $timeout ? 'provisional_timeout' : 'confirmed',
            'intent_version' => DB::raw('intent_version + 1'),
            'true_up' => $timeout ? json_encode(['reason' => 'missing_leaf_facts', 'refund_minor' => (string) $intent->amount_minor], JSON_THROW_ON_ERROR) : null,
            'true_up_due_at' => $timeout ? now()->addSeconds(config('aicore.true_up_seconds', 86400)) : null,
            'reconcile_enabled' => true, 'reason' => null, 'reconcile_token' => null, 'reconcile_error' => null, 'updated_at' => now(),
        ]);
        if ($updated === 0) {
            // Preserve the winner and its refund deadline. Never send another debit for a late fact.
            $winner = $rows->lockForUpdate()->firstOrFail();
            if ($winner->state !== 'captured') {
                throw new LogicException('Missing capture authorization.');
            }
            if ($winner->settlement_basis !== $basis) {
                $delta = json_decode($winner->true_up ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $delta['late_basis'] = $basis;
                $delta['run_id'] = $runId;
                $delta['ceiling_minor'] = $winner->amount_minor;
                $rows->update(['true_up' => json_encode($delta, JSON_THROW_ON_ERROR)]);
            }
        }

        return $updated === 1;
    }

    public function settleConservatively(AiRunIntent $intent, AiRunExecution $execution): void
    {
        DB::transactionLevel() === 0 || throw new LogicException('Timeout settlement requires Tx0.');
        ReserveRunIntent::assertProtocol($intent, 'v2');
        $send = DB::transaction(function () use ($intent, $execution): bool {
            [$current, $task, $row] = $this->locked($intent->school_id, $execution->id);
            if ($row?->id !== $intent->id || ! RunIntentBinding::matchesExecution($current, $task, $row)
                || ! RunPaymentGuard::matchesRevision($task, $row, $current)) {
                throw new LogicException('Timeout binding mismatch.');
            }
            ReserveRunIntent::assertProtocol($row, 'v2');
            if ($row->state === 'captured') {
                $this->captureOnce($row, $current->id, 'conservative_timeout');

                return false;
            }
            if (! $current->started_at?->lt(now()->subSeconds(ExecuteRunExecution::STALE_SECONDS))) {
                throw new LogicException('Run has not timed out.');
            }
            if ($row->state === 'authorized' && $row->settlement_action === 'capture'
                && $row->settlement_operation_id === $current->id) {
                return true;
            }
            if (! in_array($current->state, [AiRunExecution::RUNNING, AiRunExecution::UNCERTAIN], true)) {
                throw new LogicException('Cannot time out a known result.');
            }
            $this->authorize($row, $current->id);

            return true;
        });
        if (! $send) {
            return;
        }

        // A crash after the external commit leaves the coordinator's durable confirmation to replay.
        $record = DB::table('cllm_metering_records')->where('call_id', $intent->id)
            ->where('external_reservation_ref', $intent->reservation_id);
        $local = (clone $record)->value('state');
        if (in_array($local, ['unknown', 'settle_pending'], true)) {
            app(ReservationCoordinatorPort::class)->settleConservatively($intent->id, 'timeout_conservative_capture');
            $local = $record->value('state');
        }
        if ($local !== 'settled_conservative' && $intent->refresh()->state !== 'captured') {
            throw new LogicException('Conservative capture is unconfirmed.');
        }
        DB::transaction(fn () => $this->captureOnce($intent, $execution->id, 'conservative_timeout'));
    }

    private function attempt(string $schoolId, string $executionId, string $action): void
    {
        [$intent, $send] = $this->localTransaction($schoolId, $executionId, $action, function () use ($schoolId, $executionId, $action): array {
            [$execution, $task, $intent] = $this->locked($schoolId, $executionId);
            if ($intent === null) {
                if ($action === 'capture') {
                    (new RunPaymentGuard)->assertAdmittedForPublication($task, null);
                }
                $this->finish($execution, $task, $action, null);

                return [null, false];
            }
            ReserveRunIntent::assertProtocol($intent, $intent->controllm_plan === null ? 'v1' : 'v2');
            if (! RunIntentBinding::matchesExecution($execution, $task, $intent)
                || ($action === 'capture' && ! RunPaymentGuard::matchesRevision($task, $intent, $execution))) {
                AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->update([
                    'reason' => 'operator_needed', 'reconcile_enabled' => false,
                    'reconcile_error' => 'settlement_binding_mismatch', 'updated_at' => now(),
                ]);

                return [$intent, false];
            }
            if ($intent->reason === 'operator_needed' || ($intent->reconcile_error === 'local_finalization_failed' && $intent->reconcile_after?->isFuture())) {
                return [$intent, false];
            }
            if ($action === 'capture' && $execution->state === AiRunExecution::READY) {
                $action = $this->decideReady($execution);
            }
            if ($intent->settlement_action !== null) {
                if ($intent->settlement_basis === 'conservative_timeout' && $execution->state === AiRunExecution::READY) {
                    $this->captureOnce($intent, $executionId, 'metered');

                    return [$intent, false];
                }
                $intent->settlement_action === $action || throw new LogicException('Settlement action already selected.');
                if ($intent->settlement_outcome === 'confirmed') {
                    $this->finish($execution, $task, $action, $intent);
                } elseif ($intent->state === 'authorized' && $intent->settlement_operation_id === $executionId
                    && $execution->state === AiRunExecution::READY && $task->status === AiTaskStatus::Running
                    && $intent->reconcile_after?->isPast()) {
                    if ($intent->reconcile_attempts >= ReconcileRunPayments::MAX_ATTEMPTS || $intent->settlement_outcome === 'rejected') {
                        $intent->update(['reason' => 'operator_needed', 'reconcile_enabled' => false]);

                        return [$intent, false];
                    }
                    // Retry a lost owner reply with the same run key. The lease prevents overlapping retries.
                    $intent->update(['settlement_outcome' => 'pending', 'reconcile_attempts' => $intent->reconcile_attempts + 1,
                        'reconcile_after' => now()->addSeconds(ReconcileRunPayments::STALE_SECONDS)]);

                    return [$intent, true];
                } else {
                    AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereKey($executionId)->update(['updated_at' => now()]);
                }

                return [$intent, false];
            }
            $intent->state === AiRunIntent::RESERVED || throw new LogicException('Settlement requires a reservation.');
            if ($action === 'capture') {
                $execution->state === AiRunExecution::READY && $task->status === AiTaskStatus::Running
                    || throw new LogicException('Capture requires a known provider result and a running task.');
                $this->authorize($intent, $executionId);
            } else {
                in_array($execution->state, [AiRunExecution::QUEUED, AiRunExecution::READY], true)
                    || throw new LogicException('Cannot release while the provider outcome is uncertain.');
                in_array($task->status, [AiTaskStatus::Queued, AiTaskStatus::Running, AiTaskStatus::Cancelled], true)
                    || throw new LogicException('Task cannot be released.');
                $intent->update(['settlement_action' => 'release', 'settlement_operation_id' => $executionId, 'reconcile_enabled' => true,
                    'settlement_outcome' => 'pending', 'reason' => null]);
            }

            return [$intent->refresh(), true];
        });
        if (! $send) {
            return;
        }

        $action = $intent->settlement_action;
        try {
            $answer = $intent->protocol_version === 'v2' ? $this->metered($intent, $action) : ($action === 'capture'
                ? $this->commerce->capture($executionId, $intent->reservation_id, $intent->amount_minor)
                : $this->commerce->release($executionId, $intent->reservation_id));
        } catch (Throwable) {
            $answer = ReservationAnswer::unknown('transport_outcome_unknown');
        }
        DB::transaction(function () use ($schoolId, $executionId, $action, $answer): void {
            [, , $intent] = $this->locked($schoolId, $executionId);
            $expected = $action === 'capture' ? 'captured' : 'released';
            $confirmed = $answer->outcome === $expected && $answer->reservationId === $intent->reservation_id;
            if ($confirmed && $action === 'capture') {
                $this->confirmMetered($intent, $answer);

                return;
            }
            if ($intent->settlement_outcome !== 'pending' || $intent->settlement_operation_id !== $executionId) {
                return;
            }
            AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->update([
                'state' => $confirmed ? 'released' : $intent->state,
                'settlement_outcome' => $confirmed ? 'confirmed' : ($answer->outcome === 'rejected' ? 'rejected' : 'unknown'),
                'reason' => $confirmed ? null : ($answer->reason ?? 'settlement_outcome_unknown'), 'updated_at' => now(),
            ]);
        });
        // Capture confirmation is durable even if local finalization crashes. A replay only redoes local work.
        if (in_array($answer->outcome, ['captured', 'released'], true)) {
            $this->attempt($schoolId, $executionId, $action);
        }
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

    private function finish(AiRunExecution $execution, AiTask $task, string $action, ?AiRunIntent $intent): void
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
        if ($intent !== null) {
            (new RunPaymentGuard)->publish($task, $execution, $intent->id);
        }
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
