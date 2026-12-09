<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use AiCore\Infrastructure\ControLLM\CommerceWireQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use ControLLM\Ledger\ReservationCoordinator;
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
            app(\AiCore\Infrastructure\Voice\Drivers\LoqumVoiceSessionDriver::class)->reconcile($schoolId);
        } catch (Throwable) {
            $report['deferred']++;
        }
        $this->recoverMetered($schoolId, $report);
        $ids = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('state', AiRunIntent::RESERVED)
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
                if ($claim->controllm_plan !== null) {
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
        $rows = AiRunExecution::query()->where('school_id', $school)->whereIn('state', [AiRunExecution::RUNNING, AiRunExecution::UNCERTAIN])
            ->where('started_at', '<', now()->subSeconds(ExecuteRunExecution::STALE_SECONDS))
            ->whereIn('task_id', AiRunIntent::query()->where('school_id', $school)->whereNotNull('controllm_plan')->select('task_id'))
            ->orderBy('updated_at')->limit(100)->get();
        foreach ($rows as $execution) {
            try {
                $intent = AiRunIntent::query()->where('school_id', $school)->where('task_id', $execution->task_id)->firstOrFail();
                $plan = json_decode($intent->controllm_plan, true, flags: JSON_THROW_ON_ERROR);
                $id = $intent->reservation_id;
                $status = CommerceWireQuotaDebitAdapter::body(app(EdufyTarifflerQuotaDebitAdapter::class)->statusV2($id, ['reservation_id' => $id]));
                $attempt = 'exec:'.$plan['physical_call_id'].':1';
                if ($status['attempt'] !== $attempt || $status['reservation_id'] !== $id) {
                    $report['operator_needed']++;
                    continue;
                }
                $coordinator = app(ReservationCoordinator::class);
                $local = DB::table('cllm_metering_records')->where('call_id', $intent->id)->value('state');
                if ($local === 'reserved') {
                    $coordinator->markDispatching($intent->id, 'dispatch:'.$execution->id, $status['fence'], 1);
                    $local = 'dispatching';
                }
                if ($execution->dispatch_fence === null) {
                    AiRunExecution::query()->where('school_id', $school)->whereKey($execution->id)->whereNull('dispatch_fence')
                        ->update(['provider_attempt' => $attempt, 'provider_reservation_id' => $id, 'physical_call_id' => $plan['physical_call_id'],
                            'dispatch_fence' => $status['fence'], 'dispatch_state_version' => $status['state_version']]);
                    $execution->refresh();
                }
                if ($local === 'dispatching') {
                    $coordinator->markUnknown($intent->id);
                    $local = 'unknown';
                }
                $receipt = $this->settlement->receipt($intent, $execution);
                if ($receipt !== null && in_array($local, ['unknown', 'settled_conservative', 'refund_pending', 'overdraft_pending', 'settle_pending'], true)) {
                    $coordinator->reconcileLateReceipt($intent->id, $receipt);
                } elseif ($receipt === null && in_array($local, ['unknown', 'settle_pending'], true)) {
                    $coordinator->settleConservatively($intent->id, 'timeout_conservative_capture');
                }
            } catch (Throwable) {
                $report['deferred']++;
            }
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
            if ($row->task_id !== $initial->task_id || $row->state !== AiRunIntent::RESERVED || ! $row->reconcile_enabled || $row->reason === 'operator_needed' || $row->reconcile_attempts >= self::MAX_ATTEMPTS
                || ($row->reconcile_after !== null && $row->reconcile_after->isFuture())) {
                return null;
            }
            if ($row->task_id !== null && ($execution === null || ! RunIntentBinding::matchesExecution($execution, $task, $row))) {
                $scoped()->update(['reason' => 'operator_needed', 'reconcile_enabled' => false,
                    'reconcile_error' => 'settlement_binding_mismatch', 'updated_at' => now()]);
                $row->reason = 'operator_needed';

                return $row;
            }
            $action = $row->settlement_action;
            if ($action === null) {
                $neverStarted = $execution?->state === AiRunExecution::UNCERTAIN && $execution->started_at === null
                    && $execution->reason === 'task_not_queued_operator_needed';
                if ($row->task_id === null || ($task?->status->value === 'cancelled'
                    && (in_array($execution?->state, [AiRunExecution::QUEUED, AiRunExecution::READY], true) || $neverStarted))) {
                    $action = 'release';
                } elseif ($execution?->state === AiRunExecution::READY && $task?->status->value === 'running') {
                    $action = 'capture';
                } elseif ($execution?->state === AiRunExecution::UNCERTAIN) {
                    $scoped()->update(['reason' => 'operator_needed', 'reconcile_enabled' => false, 'reconcile_error' => 'provider_outcome_unknown', 'updated_at' => now()]);
                    $row->reason = 'operator_needed';

                    return $row;
                } else {
                    $scoped()->update(['updated_at' => now()]);

                    return null;
                }
            }
            $attempt = $row->reconcile_attempts + 1;
            $token = (string) Str::uuid7();
            $op = $row->settlement_operation_id ?? (string) Str::uuid7();
            $scoped()->update([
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
            if ($row->state !== AiRunIntent::RESERVED || $row->reconcile_token !== $claim->reconcile_token) {
                return null;
            }
            $expected = $row->settlement_action === 'capture' ? 'captured' : 'released';
            $confirmed = $answer->outcome === $expected && $answer->reservationId === $row->reservation_id;
            $operator = ! $confirmed && ($row->reconcile_attempts >= self::MAX_ATTEMPTS || str_starts_with($answer->reason ?? '', 'operator:'));
            $scoped()->update([
                'state' => $confirmed ? $expected : $row->state,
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
