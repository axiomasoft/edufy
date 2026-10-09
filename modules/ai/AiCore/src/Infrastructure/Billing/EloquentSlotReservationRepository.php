<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Billing;

use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskSlot;
use AiCore\Application\Ports\Commerce\SlotReservation;
use AiCore\Application\Ports\Commerce\SlotReservationRepository;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class EloquentSlotReservationRepository implements SlotReservationRepository
{
    /** @return numeric-string */
    public function sumActiveEstimates(string $accountId, int $ttlMinutes): string
    {
        $cutoff = now()->subMinutes($ttlMinutes);

        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentslotreservationrepository.sumActiveEstimates');
        $tasks = AiTask::query()->where('credit_account_id', $accountId);
        $active = ModelSnapshot::numericFromScalar((clone $tasks)->whereIn('status', ['queued', 'running'])->sum('estimate'));
        $confirming = ModelSnapshot::numericFromScalar($tasks->where('status', 'awaiting_confirmation')->where('created_at', '>', $cutoff)->sum('estimate'));

        return bcadd($active, $confirming, 4);
    }

    /**
     * @param  array{
     *     task_id: string,
     *     agent_code: string,
     *     subject_type: ?string,
     *     subject_id: ?string,
     *     credit_account_id: ?string,
     *     estimate: string,
     *     started_at: \DateTimeInterface,
     *     contour: ?string,
     * }  $slot
     */
    public function insert(array $slot): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentslotreservationrepository.insert');
        AiTaskSlot::query()->insert([
            'task_id' => $slot['task_id'],
            'agent_code' => $slot['agent_code'],
            'subject_type' => $slot['subject_type'],
            'subject_id' => $slot['subject_id'],
            'credit_account_id' => $slot['credit_account_id'],
            'estimate' => $slot['estimate'],
            'started_at' => $slot['started_at'],
            'contour' => $slot['contour'],
        ]);
    }

    public function deleteByTaskId(string $taskId): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentslotreservationrepository.deleteByTaskId');
        AiTaskSlot::query()->where('task_id', $taskId)->delete();
    }

    /** @return list<SlotReservation> */
    public function expiredWithoutEscalation(int $ttlMinutes): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentslotreservationrepository.expiredWithoutEscalation');
        $cutoff = now()->subMinutes($ttlMinutes);

        return array_values(AiTaskSlot::query()
            ->where('started_at', '<=', $cutoff)
            ->whereNull('reservation_escalated_at')
            ->orderBy('task_id')
            ->get()
            ->map(static fn (AiTaskSlot $slot): SlotReservation => new SlotReservation(
                taskId: $slot->task_id,
                agentCode: $slot->agent_code,
                creditAccountId: $slot->credit_account_id,
                initiatedBy: $slot->initiated_by,
            ))
            ->all());
    }

    public function markEscalated(string $taskId): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentslotreservationrepository.markEscalated');
        AiTaskSlot::query()
            ->where('task_id', $taskId)
            ->whereNull('reservation_escalated_at')
            ->update(['reservation_escalated_at' => now()]);
    }

    public function explainAggregatePlan(string $accountId, int $ttlMinutes): string
    {
        $cutoff = now()->subMinutes($ttlMinutes);

        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentslotreservationrepository.explainAggregatePlan');
        $plan = DB::select("EXPLAIN SELECT COALESCE(SUM(estimate), 0) FROM ai_tasks WHERE credit_account_id = ? AND status IN ('queued','running','awaiting_confirmation') AND (status <> 'awaiting_confirmation' OR created_at > ?)", [$accountId, $cutoff]);

        return json_encode($plan, JSON_THROW_ON_ERROR);
    }
}
