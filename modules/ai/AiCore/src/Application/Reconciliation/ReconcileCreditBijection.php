<?php

declare(strict_types=1);

namespace AiCore\Application\Reconciliation;

use AiCore\Application\Ports\Commerce\CreditEntryData;
use AiCore\Application\Ports\Commerce\CreditEntryType;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Observed legacy discrepancies are operator work, never instructions to mutate money. */
final readonly class ReconcileCreditBijection
{
    public function __construct(private CreditLedgerQuery|false|null $query = null, private TenantContext|false|null $tenant = null) {}

    public function execute(string $accountId): array
    {
        RuntimeOwnerAdmission::requireFor('ai.application.reconciliation.reconcilecreditbijection.execute', 'ai');
        $school = RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key();
        if ($school->type !== 'school' || ! Str::isUuid($accountId)) {
            throw new InvalidArgumentException('Credit audit requires an explicit school and account UUID.');
        }

        $observedAt = now();
        $taskMorph = (new AiTask)->getMorphClass();
        $consumed = [];
        $findings = [];
        $counts = ['missing_consume' => 0, 'unmatched_consume' => 0, 'durable_consumes' => 0];
        $activity = RuntimeOwnerAdmission::resolveCollaborator($this->query, CreditLedgerQuery::class)->entriesFor(accountId: $accountId);
        // The configured Commerce reader bounds pages and freezes its sequence frontier. Consume every page
        // before returning: an unavailable later page must not produce a deceptively complete audit.
        foreach (LazyCollection::make(static fn (): iterable => $activity)->values()->chunk(500) as $batch) {
            $entries = $batch->filter(static fn (CreditEntryData $entry): bool => $entry->entryType === CreditEntryType::Consume);
            $ids = $entries->filter(static fn (CreditEntryData $entry): bool => $entry->referenceType === $taskMorph && Str::isUuid($entry->referenceId ?? ''))
                ->pluck('referenceId')->unique()->values()->all();
            $tasks = AiTask::query()->whereIn('id', $ids)->get()->keyBy('id');
            $durable = $this->durableTaskIds(schoolId: $school->id, taskIds: $ids);
            foreach ($entries as $entry) {
                if ($entry->referenceType === 'bil_reservation') {
                    $counts['durable_consumes']++;

                    continue;
                }
                if ($entry->referenceType !== $taskMorph) {
                    continue;
                }
                $taskId = $entry->referenceId;
                $task = $tasks->get($taskId);
                if (isset($durable[$taskId ?? '']) || $task?->reservation_id !== null) {
                    $counts['durable_consumes']++;

                    continue;
                }
                if ($task !== null && $task->status === AiTaskStatus::Completed && $task->credit_account_id === $accountId) {
                    $consumed[$taskId] = true;

                    continue;
                }
                $counts['unmatched_consume']++;
                if (count($findings) < 1000) {
                    $findings[] = ['kind' => 'unmatched_consume', 'entry_id' => $entry->id, 'task_id' => $taskId];
                }
            }
        }

        // This is an observation across owner boundaries, not an atomic proof of a missing payment.
        // Keep the old grace period and exclude every native durable marker, including a lost task link.
        $candidates = AiTask::query()->where('credit_account_id', $accountId)
            ->where('status', AiTaskStatus::Completed->value)->where('credits_cost', '>', 0)
            ->whereNull('reservation_id')->where('finished_at', '<=', $observedAt->copy()->subMinutes(5))
            ->orderBy('id')->lazyById(500);
        foreach ($candidates->chunk(500) as $batch) {
            $durable = $this->durableTaskIds(schoolId: $school->id, taskIds: $batch->pluck('id')->all());
            foreach ($batch as $task) {
                if (isset($consumed[$task->id]) || isset($durable[$task->id])) {
                    continue;
                }
                $counts['missing_consume']++;
                if (count($findings) < 1000) {
                    $findings[] = ['kind' => 'missing_consume', 'entry_id' => null, 'task_id' => $task->id];
                }
            }
        }

        return ['mode' => 'audit_only', 'school_id' => $school->id, 'account_id' => $accountId,
            'observed_at' => $observedAt->toIso8601String(), 'operator_required' => $counts['missing_consume'] + $counts['unmatched_consume'] > 0,
            'counts' => $counts, 'findings' => $findings,
            'findings_truncated' => count($findings) < $counts['missing_consume'] + $counts['unmatched_consume'],
            'repairs' => 0];
    }

    /** @param list<string> $taskIds @return array<string, true> */
    private function durableTaskIds(string $schoolId, array $taskIds): array
    {
        $intentTasks = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereIn('task_id', $taskIds)->pluck('task_id');
        $executionTasks = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereIn('task_id', $taskIds)->pluck('task_id');

        return array_fill_keys([...$intentTasks->all(), ...$executionTasks->all()], true);
    }
}
