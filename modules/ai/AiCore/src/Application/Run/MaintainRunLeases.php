<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/** A separate worker maintains already admitted obligations; it never calls or replays the provider. */
final readonly class MaintainRunLeases
{
    public const RENEW_BEFORE_SECONDS = 180;

    public const MAX_RUNNING_SECONDS = 3600;

    public const MAX_RENEWALS = 5;

    public const MAX_RECOVERIES = 5;

    public const CLAIM_SECONDS = 60;

    public function __construct(private CommerceReservations $commerce) {}

    public static function withinWindow(AiRunExecution $execution, ?AiRunIntent $intent): bool
    {
        return $intent?->lease_maintenance !== null && $execution->started_at !== null
            && $execution->started_at->addSeconds(self::MAX_RUNNING_SECONDS)->isFuture();
    }

    public function execute(string $schoolId): array
    {
        DB::transactionLevel() === 0 || throw new LogicException('Lease maintenance must run outside a transaction.');
        TenantKey::assertColumn(app(TenantContext::class), $schoolId);
        $report = ['checked' => 0, 'confirmed' => 0, 'operator_needed' => 0];
        $ids = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('state', AiRunIntent::RESERVED)
            ->whereNull('settlement_action')->whereNotNull('task_id')->whereNull('reason')
            ->whereIn('task_id', AiRunExecution::query()->select('task_id')->where('ai_run_executions.school_id', $schoolId)->where('state', AiRunExecution::RUNNING))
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
                // First observe the owner: a lost successful reply must not become a fresh extension.
                $answer = $this->commerce->status($claim->reservation_id);
                if ($answer->reservationId === $claim->reservation_id && $answer->outcome === 'reserved') {
                    $until = CarbonImmutable::parse($answer->leaseExpiresAt);
                    if ($until->lte(now())) {
                        $answer = ReservationAnswer::unknown('operator:lease_expired_in_flight');
                    } elseif ($until->lte(CarbonImmutable::parse($claim->lease_maintenance['baseline']))) {
                        $answer = $this->commerce->renew($claim->lease_maintenance['operation_id'], $claim->reservation_id, $claim->lease_maintenance['lease_seconds']);
                    }
                } elseif ($answer->reservationId === $claim->reservation_id && $answer->outcome === 'expired') {
                    $answer = ReservationAnswer::unknown('operator:lease_expired_in_flight');
                } elseif (in_array($answer->outcome, ['captured', 'released'], true)) {
                    $answer = ReservationAnswer::unknown('operator:owner_terminal_mismatch');
                }
            } catch (Throwable) {
                $answer = ReservationAnswer::unknown('lease_transport_unknown');
            }
            $outcome = $this->record($schoolId, $claim, $answer);
            if ($outcome !== null) {
                $report[$outcome]++;
            }
        }

        return $report;
    }

    private function claim(string $schoolId, string $id): ?AiRunIntent
    {
        return DB::transaction(function () use ($schoolId, $id): ?AiRunIntent {
            [$execution, $task, $row] = $this->locked($schoolId, $id);
            if ($execution?->state === AiRunExecution::RUNNING && $execution->started_at !== null
                && $row->state === AiRunIntent::RESERVED && $row->settlement_action === null && $row->reason === null
                && ! $this->bound($execution, $task, $row)) {
                $this->operator($execution, $row, 'lease_binding_mismatch');

                return $row;
            }
            if (! $this->eligible($execution, $task, $row)) {
                return null;
            }
            $state = $row->lease_maintenance;
            if ($execution->started_at->addSeconds(self::MAX_RUNNING_SECONDS)->lte(now())) {
                $this->operator($execution, $row, 'lease_worker_deadline');

                return $row;
            }
            if ($state !== null && CarbonImmutable::parse($state['after'])->isFuture()) {
                // Rotate rows scheduled for later so a batch of 100 does not starve due obligations; timestamp only,
                // the renewal identity, body, token and counters stay exact and no owner or provider is called.
                $this->saveIntent($row, []);

                return null;
            }
            $pending = in_array($state['outcome'] ?? null, ['pending', 'unknown'], true);
            if (! $pending && $row->lease_expires_at?->lte(now())) {
                $this->operator($execution, $row, 'lease_expired_in_flight');

                return $row;
            }
            if (! $pending && $row->lease_expires_at?->gt(now()->addSeconds(self::RENEW_BEFORE_SECONDS))) {
                // Rotate long leases so a batch of 100 does not starve later due obligations.
                $this->saveIntent($row, []);

                return null;
            }
            if (! $pending) {
                if (($state['attempts'] ?? 0) >= self::MAX_RENEWALS || $row->lease_expires_at === null) {
                    $this->operator($execution, $row, 'lease_renewal_budget');

                    return $row;
                }
                $state = ['operation_id' => (string) Str::uuid7(), 'baseline' => $row->lease_expires_at->toIso8601String(),
                    'lease_seconds' => ReserveRunIntent::LEASE_SECONDS, 'attempts' => ($state['attempts'] ?? 0) + 1, 'recoveries' => 0];
            }
            if ($state['recoveries'] >= self::MAX_RECOVERIES) {
                $this->operator($execution, $row, 'lease_recovery_budget');

                return $row;
            }
            $state = array_replace($state, ['token' => (string) Str::uuid7(), 'recoveries' => $state['recoveries'] + 1,
                'after' => now()->addSeconds(self::CLAIM_SECONDS)->toIso8601String(), 'outcome' => 'pending', 'error' => null]);
            $this->saveIntent($row, ['lease_maintenance' => $state]);

            return $row;
        });
    }

    private function record(string $schoolId, AiRunIntent $claim, ReservationAnswer $answer): ?string
    {
        return DB::transaction(function () use ($schoolId, $claim, $answer): ?string {
            [$execution, $task, $row] = $this->locked($schoolId, $claim->id);
            if (! $this->eligible($execution, $task, $row)
                || ($row->lease_maintenance['token'] ?? null) !== $claim->lease_maintenance['token']) {
                return null;
            }
            $state = $row->lease_maintenance;
            $until = null;
            try {
                if ($answer->outcome === 'reserved' && $answer->reservationId === $row->reservation_id && $answer->leaseExpiresAt !== null) {
                    $until = CarbonImmutable::parse($answer->leaseExpiresAt);
                }
            } catch (Throwable) {
                // Malformed owner dates are unknown, never a lease extension.
            }
            if ($until !== null && $until->gt(now()) && $until->gt(CarbonImmutable::parse($state['baseline']))) {
                $this->saveIntent($row, ['lease_expires_at' => $until->max($row->lease_expires_at),
                    'lease_maintenance' => array_replace($state, ['token' => null, 'outcome' => 'confirmed', 'error' => null,
                        'after' => $until->subSeconds(self::RENEW_BEFORE_SECONDS)->toIso8601String()])]);

                return 'confirmed';
            }
            $error = $answer->reason ?? 'lease_outcome_unknown';
            if (str_starts_with($error, 'operator:') || $answer->outcome === 'rejected' || $state['recoveries'] >= self::MAX_RECOVERIES) {
                $this->operator($execution, $row, str_starts_with($error, 'operator:') ? substr($error, 9) : 'lease_recovery_budget');

                return 'operator_needed';
            }
            $this->saveIntent($row, ['lease_maintenance' => array_replace($state, ['token' => null, 'outcome' => 'unknown', 'error' => $error])]);

            return null;
        });
    }

    private function eligible(?AiRunExecution $execution, ?AiTask $task, AiRunIntent $intent): bool
    {
        return $execution?->state === AiRunExecution::RUNNING && $execution->started_at !== null
            && $task?->status === AiTaskStatus::Running && $this->bound($execution, $task, $intent)
            && $intent->state === AiRunIntent::RESERVED && $intent->settlement_action === null && $intent->reason === null;
    }

    private function bound(AiRunExecution $execution, ?AiTask $task, AiRunIntent $intent): bool
    {
        return $task !== null && $task->id === $intent->task_id && $execution->task_id === $task->id
            && $task->reservation_id === $intent->reservation_id && $intent->reservation_id !== null
            && $task->credit_account_id === null && $intent->account_ref === 'school:'.$intent->school_id
            && $task->agent_code === $intent->agent_code && $execution->agent_code === $task->agent_code
            && (int) bcmul($task->credits_cost, '10000', 0) === $intent->amount_minor
            && ($task->operation_id === null || $task->operation_id === $intent->operation_id)
            && ($task->request_hash === null || $task->request_hash === $intent->data_ref);
    }

    private function operator(AiRunExecution $execution, AiRunIntent $intent, string $error): void
    {
        $this->saveIntent($intent, ['reason' => 'operator_needed', 'reconcile_enabled' => false, 'reconcile_error' => $error,
            'lease_maintenance' => array_replace($intent->lease_maintenance ?? [], ['token' => null, 'outcome' => 'operator_needed', 'error' => $error])]);
        AiRunExecution::query()->where('ai_run_executions.school_id', $intent->school_id)->whereKey($execution->id)
            ->update(['state' => AiRunExecution::UNCERTAIN, 'reason' => $error, 'updated_at' => now()]);
    }

    private function saveIntent(AiRunIntent $intent, array $values): void
    {
        $intent->forceFill($values);
        if (isset($values['lease_maintenance'])) {
            $values['lease_maintenance'] = json_encode($values['lease_maintenance'], JSON_THROW_ON_ERROR);
        }
        AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id)->update($values + ['updated_at' => now()]);
    }

    private function locked(string $schoolId, string $id): array
    {
        $query = static fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($id);
        $initial = $query()->firstOrFail();
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->where('task_id', $initial->task_id)->lockForUpdate()->first();
        $task = AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($initial->task_id)->lockForUpdate()->first();

        return [$execution, $task, $query()->lockForUpdate()->firstOrFail()];
    }
}
