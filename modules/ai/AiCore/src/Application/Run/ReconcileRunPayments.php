<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Ports\ControLLM\MeteredQuotaDebitPort;
use AiCore\Application\Ports\ControLLM\QuotaDebitWireBody;
use AiCore\Application\Ports\ControLLM\ReceiptAttestorPort;
use AiCore\Application\Ports\ControLLM\ReservationCoordinatorPort;
use AiCore\Application\Ports\Voice\VoiceSessionReconciler;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/** Status first, bounded retries with the original settlement key, and safe orphan compensation. No LLM calls. */
final readonly class ReconcileRunPayments
{
    public const MAX_ATTEMPTS = 5;

    public const STALE_SECONDS = 60;

    public function __construct(private CommerceReservations $commerce, private SettleRunExecution $settlement) {}

    /** @return array{checked: int, retried: int, confirmed: int, compensated: int, operator_needed: int, deferred: int} */
    public function execute(string $schoolId): array
    {
        DB::transactionLevel() === 0 || throw new LogicException('Reconcile must run outside a transaction.');
        TenantKey::assertColumn(app(TenantContext::class), $schoolId);
        $report = ['checked' => 0, 'retried' => 0, 'confirmed' => 0, 'compensated' => 0, 'operator_needed' => 0, 'deferred' => 0];
        try {
            app(VoiceSessionReconciler::class)->reconcile($schoolId);
        } catch (Throwable) {
            $report['deferred']++;
        }
        $this->recoverMetered($schoolId, $report);
        $this->processTrueUps($schoolId, $report);
        $ids = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereIn('state', [AiRunIntent::RESERVED, 'authorized'])
            ->where('reconcile_enabled', true)->where('reconcile_attempts', '<', self::MAX_ATTEMPTS)
            ->where('updated_at', '<=', now()->subSeconds(self::STALE_SECONDS))
            ->where('reconcile_after', '<=', now())
            ->orderBy('updated_at')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            $claim = $this->claim($schoolId, (string) $id);
            if ($claim === null) {
                continue;
            }
            if ($claim->reason === 'operator_needed') {
                $report['operator_needed']++;

                continue;
            }
            $report['checked']++;
            try {
                ReserveRunIntent::assertProtocol($claim, $claim->controllm_plan === null ? 'v1' : 'v2');
                if ($claim->protocol_version === 'v2') {
                    $answer = $this->settlement->metered($claim, $claim->settlement_action);
                } else {
                    $status = $this->commerce->status($claim->reservation_id);
                    $expected = $claim->settlement_action === 'capture' ? 'captured' : 'released';
                    if ($status->outcome === $expected && $status->reservationId === $claim->reservation_id) {
                        $answer = $status;
                    } elseif (in_array($status->outcome, ['captured', 'released'], true)) {
                        $answer = ReservationAnswer::unknown('operator:owner_terminal_mismatch');
                    } elseif (in_array($status->outcome, ['reserved', 'expired'], true) && $status->reservationId === $claim->reservation_id) {
                        $report['retried']++;
                        $answer = $claim->settlement_action === 'capture'
                            ? $this->commerce->capture($claim->settlement_operation_id, $claim->reservation_id, $claim->amount_minor)
                            : $this->commerce->release($claim->settlement_operation_id, $claim->reservation_id);
                    } else {
                        $answer = ReservationAnswer::unknown('status_unavailable');
                    }
                }
            } catch (Throwable) {
                $answer = ReservationAnswer::unknown('transport_outcome_unknown');
            }
            $outcome = $this->record($schoolId, $claim, $answer);
            if ($outcome === 'confirmed') {
                $report['confirmed']++;
                if ($claim->task_id === null && $claim->settlement_action === 'release') {
                    $report['compensated']++;
                }
                $execution = $claim->task_id === null ? null : AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->where('task_id', $claim->task_id)->first();
                if ($execution !== null) {
                    $this->finish($schoolId, $execution->id, $claim->settlement_action, $report);
                }
            } elseif ($outcome === 'operator_needed') {
                $report['operator_needed']++;
            }
        }

        // Confirmation is itself the durable continuation. A process can die before finish() or its failure
        // marker, including on the last financial attempt. Local failure backoff/operator limits still apply
        // through reconcile_enabled/reconcile_after; unlinked compensated orphans have no local work.
        $local = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereIn('state', ['captured', 'released'])
            ->where('settlement_outcome', 'confirmed')->whereNotNull('task_id')->where('reconcile_enabled', true)
            ->where('reconcile_after', '<=', now())->orderBy('updated_at')->limit(100)->get();
        foreach ($local as $intent) {
            $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->where('task_id', $intent->task_id)->first();
            if ($execution !== null) {
                $this->finish($schoolId, $execution->id, $intent->settlement_action, $report);
            }
        }

        return $report;
    }

    private function recoverMetered(string $school, array &$report): void
    {
        $rows = AiRunExecution::query()->where('ai_run_executions.school_id', $school)
            ->whereIn('state', [AiRunExecution::RUNNING, AiRunExecution::UNCERTAIN, AiRunExecution::READY])
            ->where('started_at', '<', now()->subSeconds(ExecuteRunExecution::STALE_SECONDS))
            ->whereIn('task_id', AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereNotNull('controllm_plan')
                ->whereIn('state', [AiRunIntent::RESERVED, 'authorized'])->select('task_id'))
            ->orderBy('updated_at')->limit(100)->get();
        foreach ($rows as $execution) {
            try {
                $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school)->where('task_id', $execution->task_id)->firstOrFail();
                ReserveRunIntent::assertProtocol($intent, 'v2');
                $local = DB::table('cllm_metering_records')->where('call_id', $intent->id)->value('state');
                if ($local === 'settled_conservative') {
                    // Replay the local CAS even if an answer arrived after the owner commit.
                    $this->settlement->settleConservatively($intent, $execution);

                    continue;
                }
                if ($execution->state === AiRunExecution::READY) {
                    continue;
                }
                $plan = json_decode($intent->controllm_plan, true, flags: JSON_THROW_ON_ERROR);
                $id = $intent->reservation_id;
                $status = QuotaDebitWireBody::body(app(MeteredQuotaDebitPort::class)->statusV2($id, ['reservation_id' => $id]));
                $attempt = 'exec:'.$plan['physical_call_id'].':1';
                if ($status['attempt'] !== $attempt || $status['reservation_id'] !== $id) {
                    $report['operator_needed']++;

                    continue;
                }
                $coordinator = app(ReservationCoordinatorPort::class);
                if ($local === 'reserved') {
                    $coordinator->markDispatching($intent->id, 'dispatch:'.$execution->id, $status['fence'], 1);
                    $local = 'dispatching';
                }
                if ($execution->dispatch_fence === null) {
                    AiRunExecution::query()->where('ai_run_executions.school_id', $school)->whereKey($execution->id)->whereNull('dispatch_fence')
                        ->update(['provider_attempt' => $attempt, 'provider_reservation_id' => $id, 'physical_call_id' => $plan['physical_call_id'],
                            'dispatch_fence' => $status['fence'], 'dispatch_state_version' => $status['state_version']]);
                    $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school)
                        ->whereKey($execution->id)->firstOrFail();
                }
                if ($local === 'dispatching') {
                    $coordinator->markUnknown($intent->id);
                    $local = 'unknown';
                }
                // A receipt alone is not an approved answer. Only READY runs may select normal capture.
                if (in_array($local, ['unknown', 'settle_pending'], true) && $this->settlement->receipt($intent, $execution) === null) {
                    $this->settlement->settleConservatively($intent, $execution);
                }
            } catch (Throwable) {
                $report['deferred']++;
            }
        }
    }

    private function processTrueUps(string $school, array &$report): void
    {
        $due = AiRunIntent::query()->where('ai_run_intents.school_id', $school)->where('state', 'captured')
            ->where('settlement_basis', 'conservative_timeout')->where('settlement_outcome', 'provisional_timeout')
            ->where('true_up_due_at', '<=', now())->orderBy('true_up_due_at')->limit(100)->get();
        foreach ($due as $intent) {
            try {
                ReserveRunIntent::assertProtocol($intent, 'v2');
                $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school)->where('task_id', $intent->task_id)
                    ->whereKey($intent->settlement_operation_id)->where('provider_reservation_id', $intent->reservation_id)->firstOrFail();
                $delta = json_decode($intent->true_up, true, flags: JSON_THROW_ON_ERROR);
                $blocked = $execution->state === AiRunExecution::READY && $this->settlement->decideReady($execution) === 'release';
                $receipt = $blocked || isset($delta['refund_key']) ? null : $this->settlement->receipt($intent, $execution);
                if ($receipt !== null) {
                    app(ReservationCoordinatorPort::class)->reconcileLateReceipt($intent->id, $receipt);
                    $state = DB::table('cllm_metering_records')->where('call_id', $intent->id)->value('state');
                    if ($state !== 'settled') {
                        throw new LogicException('Late receipt is still pending.');
                    }
                } else {
                    $this->refundTimeout($intent, $execution, $delta, $blocked);
                }
                AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)->where('intent_version', $intent->intent_version)
                    ->where('settlement_basis', 'conservative_timeout')->update(['true_up_due_at' => null, 'reconcile_enabled' => false]);
            } catch (Throwable) {
                $report['deferred']++;
            }
        }
    }

    private function refundTimeout(AiRunIntent $intent, AiRunExecution $execution, array $delta, bool $blocked): void
    {
        $wire = app(MeteredQuotaDebitPort::class);
        $id = $intent->reservation_id;
        $key = 'timeout-refund:'.$execution->id;
        $amount = (string) $intent->amount_minor;
        $lookup = $wire->statusV2($id, ['reservation_id' => $id]);
        $status = $lookup->data['result'] ?? [];
        if (! $lookup->ok() || $lookup->pending() || ($status['reservation_id'] ?? null) !== $id || $status['attempt'] !== $execution->provider_attempt
            || $status['fence'] !== $execution->dispatch_fence) {
            throw new LogicException('Refund dispatch mismatch.');
        }
        $effect = $status['effects']['refund_effect'];
        if ($status['state'] === 'settled' && $effect['status'] === 'applied' && $effect['effect_key'] === $key
            && $effect['credits_minor'] === $amount) {
            return;
        }
        if ($status['state'] !== 'settled_conservative') {
            throw new LogicException('Missing conservative owner capture.');
        }
        if (! isset($delta['refund_key'])) {
            if (! $blocked && ($execution->provider_receipt !== null || DB::table('cllm_cost_leaf_events')->where([
                'tenant_scope' => 'school:'.$intent->school_id, 'run_id' => $execution->id, 'kind' => 'known',
            ])->exists())) {
                throw new LogicException('Existing usage requires receipt reconciliation.');
            }
            // Freeze the decision before IO. A lost reply must replay the same correction, even if a receipt arrives.
            $delta['refund_key'] = $key;
            $delta['reason'] = $blocked ? 'policy_rejected' : 'missing_leaf_facts';
            $claimed = AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id)
                ->where('intent_version', $intent->intent_version)->where('true_up_due_at', $intent->true_up_due_at)
                ->where('true_up', $intent->true_up)->update(['true_up' => json_encode($delta, JSON_THROW_ON_ERROR)]);
            $claimed === 1 || throw new LogicException('True-up changed before refund.');
        }
        // Sign the expired window as a zero-billable correction, without manufacturing a provider leaf.
        $zero = array_fill_keys(['uncached_input_tokens', 'cached_input_tokens', 'cache_write_tokens', 'output_tokens',
            'reasoning_tokens', 'audio_input_ms', 'audio_output_ms', 'image_units', 'embedding_tokens', 'ocr_pages',
            'cache_storage_token_hours'], 0);
        $proof = app(ReceiptAttestorPort::class)->attest($key, $intent->true_up_due_at,
            $execution->provider_attempt, $id, $execution->dispatch_fence, $zero);
        $refund = $wire->refundV2($key, [
            'reservation_id' => $id, 'refund_key' => $key, 'fact_id' => $status['fact_id'],
            'predecessor_revision' => $status['usage_revision'], 'predecessor_digest' => $status['usage_revision_digest'],
            'final_actual_credits_minor' => '0', 'refund_credits_minor' => $amount, 'reason' => $delta['reason'],
            'provider_receipt_proof' => $proof, 'confirmed_breakdown' => $zero,
        ]);
        $reply = $refund->data['result'] ?? [];
        if (! $refund->ok() || $refund->pending() || ($reply['reservation_id'] ?? null) !== $id
            || $reply['state'] !== 'settled' || $reply['effect_key'] !== $key
            || $reply['refunded_credits_minor'] !== $amount || $reply['settled_credits_minor'] !== '0') {
            throw new LogicException('Missing refund confirmation.');
        }
    }

    private function finish(string $schoolId, string $executionId, string $action, array &$report): void
    {
        try {
            $this->settlement->execute($schoolId, $executionId, $action);
        } catch (Throwable) {
            // The settlement action persisted a bounded local failure; expose the hold in the command's report.
            $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereKey($executionId)->firstOrFail();
            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('task_id', $execution->task_id)->firstOrFail();
            $report[$intent->reason === 'operator_needed' ? 'operator_needed' : 'deferred']++;

            return;
        }
        // A confirmed payment may be held before local finalization without throwing or repeating owner IO.
        if (AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('reason', 'operator_needed')
            ->whereIn('task_id', AiRunExecution::query()->select('task_id')->where('ai_run_executions.school_id', $schoolId)->whereKey($executionId))->exists()) {
            $report['operator_needed']++;
        }
    }

    private function claim(string $schoolId, string $id): ?AiRunIntent
    {
        return DB::transaction(function () use ($schoolId, $id): ?AiRunIntent {
            $scoped = static fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($id);
            // Same lock order as worker/settlement: execution -> task -> intent; never choose from a stale task state.
            $initial = $scoped()->firstOrFail();
            $execution = $initial->task_id === null ? null : AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->where('task_id', $initial->task_id)->lockForUpdate()->first();
            $task = $initial->task_id === null ? null : AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($initial->task_id)->lockForUpdate()->first();
            $row = $scoped()->lockForUpdate()->firstOrFail();
            if ($row->task_id !== $initial->task_id || ! in_array($row->state, [AiRunIntent::RESERVED, 'authorized'])
                || ! $row->reconcile_enabled || $row->reason === 'operator_needed' || $row->reconcile_attempts >= self::MAX_ATTEMPTS
                || ($row->reconcile_after !== null && $row->reconcile_after->isFuture())) {
                return null;
            }
            if ($row->task_id !== null && ($execution === null || ! RunIntentBinding::matchesExecution($execution, $task, $row)
                || ! RunPaymentGuard::matchesRevision($task, $row, $execution)
                || ($row->settlement_operation_id !== null && $row->settlement_operation_id !== $execution->id))) {
                $scoped()->update(['reason' => 'operator_needed', 'reconcile_enabled' => false,
                    'reconcile_error' => 'settlement_binding_mismatch', 'updated_at' => now()]);
                $row->reason = 'operator_needed';

                return $row;
            }
            $action = $row->settlement_action;
            // Stale v2 attempts belong to recoverMetered until an actual output is available.
            if ($row->controllm_plan !== null && $execution?->started_at !== null
                && in_array($execution->state, [AiRunExecution::RUNNING, AiRunExecution::UNCERTAIN], true)) {
                return null;
            }
            if ($action === null) {
                $neverStarted = $execution !== null && $execution->state === AiRunExecution::UNCERTAIN && $execution->started_at === null
                    && $execution->reason === 'task_not_queued_operator_needed';
                if ($row->task_id === null || ($task?->status->value === 'cancelled'
                    && (in_array($execution->state, [AiRunExecution::QUEUED, AiRunExecution::READY], true) || $neverStarted))) {
                    $action = 'release';
                } elseif ($execution->state === AiRunExecution::READY && $task?->status->value === 'running') {
                    $action = $this->settlement->decideReady($execution);
                } elseif ($execution->state === AiRunExecution::UNCERTAIN) {
                    $scoped()->update(['reason' => 'operator_needed', 'reconcile_enabled' => false, 'reconcile_error' => 'provider_outcome_unknown', 'updated_at' => now()]);
                    $row->reason = 'operator_needed';

                    return $row;
                } else {
                    $scoped()->update(['updated_at' => now()]);

                    return null;
                }
            }
            if ($action === 'capture' && ($execution?->state !== AiRunExecution::READY || $task?->status->value !== 'running'
                || ($row->settlement_action !== null && $this->settlement->decideReady($execution) !== 'capture'))) {
                $scoped()->update(['reason' => 'operator_needed', 'reconcile_enabled' => false,
                    'reconcile_error' => 'capture_policy_mismatch', 'updated_at' => now()]);
                $row->reason = 'operator_needed';

                return $row;
            }
            $attempt = $row->reconcile_attempts + 1;
            $token = (string) Str::uuid7();
            $op = $execution->id ?? $row->settlement_operation_id ?? (string) Str::uuid7();
            $scoped()->update([
                'state' => $action === 'capture' ? 'authorized' : AiRunIntent::RESERVED,
                'settlement_action' => $action, 'settlement_operation_id' => $op, 'settlement_outcome' => $row->settlement_outcome ?? 'pending',
                'reconcile_attempts' => $attempt, 'reconcile_token' => $token, 'reconcile_after' => now()->addSeconds(min(900, 60 * (2 ** ($attempt - 1)))), 'updated_at' => now(),
            ]);

            return $scoped()->firstOrFail();
        });
    }

    private function record(string $schoolId, AiRunIntent $claim, ReservationAnswer $answer): ?string
    {
        return DB::transaction(function () use ($schoolId, $claim, $answer): ?string {
            $scoped = static fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($claim->id);
            $row = $scoped()->lockForUpdate()->firstOrFail();
            if ($row->settlement_operation_id !== $claim->settlement_operation_id || $row->settlement_action !== $claim->settlement_action) {
                return null;
            }
            $expected = $row->settlement_action === 'capture' ? 'captured' : 'released';
            $confirmed = $answer->outcome === $expected && $answer->reservationId === $row->reservation_id;
            $lateCapture = $confirmed && $expected === 'captured' && $row->state === 'captured';
            if (! $lateCapture && ($row->state !== $claim->state || $row->reconcile_token !== $claim->reconcile_token)) {
                return null;
            }
            if ($confirmed && $expected === 'captured') {
                return $this->settlement->confirmMetered($row, $answer) ? 'confirmed' : null;
            }
            $operator = ! $confirmed && ($row->reconcile_attempts >= self::MAX_ATTEMPTS || str_starts_with($answer->reason ?? '', 'operator:'));
            $scoped()->update([
                'state' => $confirmed ? 'released' : $row->state,
                'settlement_outcome' => $confirmed ? 'confirmed' : ($answer->outcome === 'rejected' ? 'rejected' : 'unknown'),
                'reason' => $operator ? 'operator_needed' : null,
                'reconcile_enabled' => ! $operator,
                'reconcile_error' => $confirmed ? null : ($answer->reason ?? 'settlement_outcome_unknown'),
                'reconcile_token' => null, 'updated_at' => now(),
            ]);

            return $confirmed ? 'confirmed' : ($operator ? 'operator_needed' : 'unknown');
        });
    }
}
