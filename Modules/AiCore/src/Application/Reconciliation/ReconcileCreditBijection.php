<?php

declare(strict_types=1);

namespace AiCore\Application\Reconciliation;

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Events\CreditBijectionRepair;
use AiCore\Domain\Models\AiTask;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Metrics\BillingMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\TenantContext;

final readonly class ReconcileCreditBijection
{
    /** @var list<string> */
    private const SCHOOL_HOLDER_TYPES = ['org_schools', 'SchoolOrg\\Domain\\Models\\School'];

    public function __construct(
        private CreditLedger $ledger,
        private AuditPort $audit,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private BillingMetrics $metrics,
        private LifecycleSchoolDirectory $schools,
    ) {}

    /**
     * @return array{
     *     tasks_backfilled:int,
     *     orphan_adjustments:int,
     *     repairs:int
     * }
     */
    public function execute(): array
    {
        return $this->tenant->runPlatform(function (): array {
            $tasksBackfilled = $this->backfillMissingConsumes();
            $orphanAdjustments = $this->compensateConsumeOrphans();

            return [
                'tasks_backfilled' => $tasksBackfilled,
                'orphan_adjustments' => $orphanAdjustments,
                'repairs' => $tasksBackfilled + $orphanAdjustments,
            ];
        });
    }

    private function backfillMissingConsumes(): int
    {
        $repaired = 0;
        $cutoff = now()->subMinutes(5);
        $taskMorph = (new AiTask)->getMorphClass();

        foreach ($this->schools->schoolIds() as $schoolId) {
            $repaired += (int) $this->tenant->runForSchool(
                schoolId: (string) $schoolId,
                operation: fn (): int => $this->backfillForScope(cutoff: $cutoff, taskMorph: $taskMorph),
            );
        }

        $repaired += (int) $this->tenant->runPlatform(
            fn (): int => $this->backfillForScope(cutoff: $cutoff, taskMorph: $taskMorph, platformOnly: true),
        );

        return $repaired;
    }

    private function backfillForScope(Carbon $cutoff, string $taskMorph, bool $platformOnly = false): int
    {
        $repaired = 0;
        $query = AiTask::query()
            ->where('status', AiTaskStatus::Completed->value)
            ->where('credits_cost', '>', 0)
            ->whereNull('credit_entry_id')
            ->where('finished_at', '<=', $cutoff)
            ->orderBy('id');

        if ($platformOnly) {
            $query->whereNull('school_id');
        }

        $query->chunkById(100, function ($tasks) use (&$repaired, $taskMorph): void {
            foreach ($tasks as $task) {
                if ($this->repairTask(task: $task, taskMorph: $taskMorph)) {
                    $repaired++;
                }
            }
        });

        return $repaired;
    }

    private function repairTask(AiTask $task, string $taskMorph): bool
    {
        $cacheKey = "aicore.credit_backfill.{$task->id}";
        if (Cache::has($cacheKey)) {
            return false;
        }

        $existingId = CreditEntry::query()
            ->where('entry_type', 'consume')
            ->where('reference_type', $taskMorph)
            ->where('reference_id', $task->id)
            ->value('id');

        if (is_string($existingId)) {
            $this->updateTaskCreditEntry(task: $task, entryId: $existingId);
            Cache::forever($cacheKey, true);

            return false;
        }

        $accountId = $task->credit_account_id;
        if ($accountId === null) {
            return false;
        }

        $entry = $this->ledger->consume(
            accountId: $accountId,
            amount: number_format((float) $task->credits_cost, 4, '.', ''),
            referenceType: $taskMorph,
            referenceId: $task->id,
            actorId: $task->initiated_by,
        );

        $this->updateTaskCreditEntry(task: $task, entryId: $entry->id);
        $this->recordRepair(
            kind: 'task_backfill',
            accountId: $accountId,
            referenceId: $task->id,
            entryId: $entry->id,
        );
        Cache::forever($cacheKey, true);

        return true;
    }

    private function compensateConsumeOrphans(): int
    {
        $repaired = 0;
        $taskMorph = (new AiTask)->getMorphClass();

        CreditEntry::query()
            ->where('entry_type', 'consume')
            ->where('reference_type', $taskMorph)
            ->orderBy('created_at')
            ->chunkById(100, function ($entries) use (&$repaired): void {
                foreach ($entries as $entry) {
                    if ($this->isOrphanConsume(entry: $entry) && $this->compensateOrphan(entry: $entry)) {
                        $repaired++;
                    }
                }
            });

        return $repaired;
    }

    private function isOrphanConsume(CreditEntry $entry): bool
    {
        if ($entry->reference_id === null) {
            return false;
        }

        $schoolId = $this->schoolIdForAccount(accountId: $entry->account_id);
        if ($schoolId === null) {
            return true;
        }

        return ! $this->tenant->runForSchool(
            schoolId: $schoolId,
            operation: fn (): bool => AiTask::query()
                ->whereKey($entry->reference_id)
                ->where('status', AiTaskStatus::Completed->value)
                ->exists(),
        );
    }

    private function compensateOrphan(CreditEntry $entry): bool
    {
        $cacheKey = "aicore.credit_orphan.{$entry->id}";
        if (Cache::has($cacheKey)) {
            return false;
        }

        $comment = "Reconcile orphan consume for entry {$entry->id}";
        $adjustment = $this->ledger->adjustment(
            accountId: $entry->account_id,
            delta: bcmul((string) $entry->delta, '-1', 4),
            comment: $comment,
            referenceType: $entry->reference_type,
            referenceId: $entry->reference_id,
        );

        $this->recordRepair(
            kind: 'orphan_adjustment',
            accountId: $entry->account_id,
            referenceId: (string) $entry->reference_id,
            entryId: $adjustment->id,
        );
        Cache::forever($cacheKey, true);

        return true;
    }

    private function updateTaskCreditEntry(AiTask $task, string $entryId): void
    {
        if (is_string($task->school_id) && $task->school_id !== '') {
            $this->tenant->runForSchool(
                schoolId: $task->school_id,
                operation: fn (): int => AiTask::query()->whereKey($task->id)->update(['credit_entry_id' => $entryId]),
            );

            return;
        }

        $this->tenant->runPlatform(
            fn (): int => AiTask::query()->whereKey($task->id)->whereNull('school_id')->update(['credit_entry_id' => $entryId]),
        );
    }

    private function schoolIdForAccount(string $accountId): ?string
    {
        $schoolId = CreditAccount::query()
            ->where('id', $accountId)
            ->whereIn('holder_type', self::SCHOOL_HOLDER_TYPES)
            ->value('holder_id');

        return is_string($schoolId) ? $schoolId : null;
    }

    private function recordRepair(string $kind, string $accountId, string $referenceId, string $entryId): void
    {
        $this->audit->write(new AuditRecord(
            action: 'aicore.reconcile.credit_repair',
            actorId: null,
            schoolId: $this->tenant->schoolId(),
            objectType: 'ai_task',
            objectId: $referenceId,
            payload: [
                'kind' => $kind,
                'account_id' => $accountId,
                'entry_id' => $entryId,
            ],
        ));

        $this->events->publish(new CreditBijectionRepair(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: [
                'kind' => $kind,
                'account_id' => $accountId,
                'task_id' => $referenceId,
                'entry_id' => $entryId,
            ],
        ));

        $this->metrics->recordBijectionRepair();
    }
}
