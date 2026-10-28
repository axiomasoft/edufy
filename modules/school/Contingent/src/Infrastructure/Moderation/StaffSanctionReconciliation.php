<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Moderation;

use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\SanctionProjectionRun;
use Contingent\Infrastructure\Messaging\SanctionEventsConsumer;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Bounded effects and resume position commit together in the current owner generation. */
final readonly class StaffSanctionReconciliation
{
    public function __construct(private SanctionEventsConsumer $consumer, private TenantContext $tenant) {}

    /** @return array{processed: int, complete: bool} */
    public function advance(?string $schoolId, int $pageSize = 100): array
    {
        if ($pageSize < 1 || $pageSize > 500 || ($schoolId !== null && ! Str::isUuid($schoolId))) {
            throw new LogicException('Reconciliation requires an exact scope and a page size from 1 to 500.');
        }
        $this->tenant->assertKey($schoolId === null ? TenantKey::platform() : new TenantKey('school', $schoolId));

        return DB::transaction(function () use ($schoolId, $pageSize): array {
            SanctionProjectionCoverage::lock();
            (new SanctionProjectionCoverage)->snapshots($schoolId);
            $run = SanctionProjectionRun::query()->findOrFail($schoolId ?? 'platform');
            if ($run->reconciliation_complete) {
                return ['processed' => 0, 'complete' => true];
            }
            $records = SanctionProjectionRecord::query()->where('snapshot_id', $run->snapshot_id)
                ->where('school_id', $schoolId)
                ->when($run->reconciliation_after_id !== null, fn ($query) => $query->where('id', '>', $run->reconciliation_after_id))
                ->orderBy('id')->limit($pageSize + 1)->get();
            foreach ($records->take($pageSize) as $record) {
                $this->consumer->reconcile($record);
                $run->reconciliation_after_id = $record->id;
            }
            $run->reconciliation_complete = $records->count() <= $pageSize;
            $run->save();

            return ['processed' => min($pageSize, $records->count()), 'complete' => $run->reconciliation_complete];
        });
    }
}
