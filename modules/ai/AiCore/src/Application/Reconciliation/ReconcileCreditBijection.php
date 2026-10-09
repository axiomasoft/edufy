<?php

declare(strict_types=1);

namespace AiCore\Application\Reconciliation;

use AiCore\Application\Ports\Commerce\BillingMetrics;
use AiCore\Application\Ports\Commerce\CreditEntryData;
use AiCore\Application\Ports\Commerce\CreditLedger;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Events\CreditBijectionRepair;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

final readonly class ReconcileCreditBijection
{
    public function __construct(
        private CreditLedger|false|null $ledger = null,
        private CreditLedgerQuery|false|null $query = null,
        private AuditPort|false|null $audit = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
        private BillingMetrics|false|null $metrics = null,
        private LifecycleSchoolDirectory|false|null $schools = null,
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
        return OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function (): array {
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
        OwnerAdmission::require('ai.application.reconciliation.reconcilecreditbijection.backfillMissingConsumes');
        $repaired = 0;
        $cutoff = now()->subMinutes(5);
        $taskMorph = (new AiTask)->getMorphClass();

        foreach (OwnerAdmission::resolve($this->schools, LifecycleSchoolDirectory::class)->schoolIds() as $schoolId) {
            $repaired += (int) OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(
                schoolId: (string) $schoolId,
                operation: fn (): int => $this->backfillForScope(cutoff: $cutoff, taskMorph: $taskMorph),
            );
        }

        $repaired += (int) OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(
            fn (): int => $this->backfillForScope(cutoff: $cutoff, taskMorph: $taskMorph, platformOnly: true),
        );

        return $repaired;
    }

    private function backfillForScope(Carbon $cutoff, string $taskMorph, bool $platformOnly = false): int
    {
        $repaired = 0;
        OwnerAdmission::require('ai.application.reconciliation.reconcilecreditbijection.backfillForScope');
        $query = AiTask::query()
            ->where('status', AiTaskStatus::Completed->value)
            ->where('credits_cost', '>', 0)
            ->whereNotExists(function (Builder $query) use ($taskMorph): void {
                $query->selectRaw('1')->from('bil_credit_entries as entry')
                    ->whereColumn('entry.reference_id', 'ai_tasks.id')
                    ->where('entry.reference_type', $taskMorph)
                    ->where('entry.entry_type', 'consume');
            })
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
        OwnerAdmission::require('ai.application.reconciliation.reconcilecreditbijection.repairTask');
        $cacheKey = "aicore.credit_backfill.{$task->id}";
        if (Cache::has($cacheKey)) {
            return false;
        }

        $existingId = OwnerAdmission::resolve($this->query, CreditLedgerQuery::class)->consumeEntryId(
            referenceType: $taskMorph,
            referenceId: $task->id,
        );

        if (is_string($existingId)) {
            Cache::forever($cacheKey, true);

            return false;
        }

        $accountId = $task->credit_account_id;
        if ($accountId === null) {
            return false;
        }

        $entry = OwnerAdmission::resolve($this->ledger, CreditLedger::class)->consume(
            accountId: $accountId,
            amount: number_format((float) $task->credits_cost, 4, '.', ''),
            referenceType: $taskMorph,
            referenceId: $task->id,
            actorId: $task->initiated_by,
        );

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
        OwnerAdmission::require('ai.application.reconciliation.reconcilecreditbijection.compensateConsumeOrphans');
        $repaired = 0;
        $taskMorph = (new AiTask)->getMorphClass();

        OwnerAdmission::resolve($this->query, CreditLedgerQuery::class)->chunkConsumeEntriesByReferenceType(
            referenceType: $taskMorph,
            size: 100,
            callback: function (array $entries) use (&$repaired): void {
                foreach ($entries as $entry) {
                    if ($this->isOrphanConsume(entry: $entry) && $this->compensateOrphan(entry: $entry)) {
                        $repaired++;
                    }
                }
            },
        );

        return $repaired;
    }

    private function isOrphanConsume(CreditEntryData $entry): bool
    {
        OwnerAdmission::require('ai.application.reconciliation.reconcilecreditbijection.isOrphanConsume');
        if ($entry->referenceId === null) {
            return false;
        }

        $schoolId = OwnerAdmission::resolve($this->query, CreditLedgerQuery::class)->schoolHolderId(accountId: $entry->accountId);
        if ($schoolId === null) {
            return true;
        }

        return ! OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(
            schoolId: $schoolId,
            operation: fn (): bool => AiTask::query()
                ->whereKey($entry->referenceId)
                ->where('status', AiTaskStatus::Completed->value)
                ->exists(),
        );
    }

    private function compensateOrphan(CreditEntryData $entry): bool
    {
        OwnerAdmission::require('ai.application.reconciliation.reconcilecreditbijection.compensateOrphan');
        $cacheKey = "aicore.credit_orphan.{$entry->id}";
        if (Cache::has($cacheKey)) {
            return false;
        }

        $comment = "Reconcile orphan consume for entry {$entry->id}";
        $adjustment = OwnerAdmission::resolve($this->ledger, CreditLedger::class)->adjustment(
            accountId: $entry->accountId,
            delta: bcmul($entry->delta, '-1', 4),
            comment: $comment,
            referenceType: $entry->referenceType,
            referenceId: $entry->referenceId,
        );

        $this->recordRepair(
            kind: 'orphan_adjustment',
            accountId: $entry->accountId,
            referenceId: (string) $entry->referenceId,
            entryId: $adjustment->id,
        );
        Cache::forever($cacheKey, true);

        return true;
    }

    private function recordRepair(string $kind, string $accountId, string $referenceId, string $entryId): void
    {
        OwnerAdmission::require('ai.application.reconciliation.reconcilecreditbijection.recordRepair');
        OwnerAdmission::resolve($this->audit, AuditPort::class)->write(new AuditRecord(
            action: 'aicore.reconcile.credit_repair',
            actorId: null,
            schoolId: OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId(),
            objectType: 'ai_task',
            objectId: $referenceId,
            payload: [
                'kind' => $kind,
                'account_id' => $accountId,
                'entry_id' => $entryId,
            ],
        ));

        OwnerAdmission::resolve($this->events, EventBus::class)->publish(new CreditBijectionRepair(
            tenant: OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: OwnerAdmission::resolve($this->registry, EventRegistry::class),
            payload: [
                'kind' => $kind,
                'account_id' => $accountId,
                'task_id' => $referenceId,
                'entry_id' => $entryId,
            ],
        ));

        OwnerAdmission::resolve($this->metrics, BillingMetrics::class)->recordBijectionRepair();
    }
}
