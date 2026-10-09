<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class OrphanConsumeEntryDetector
{
    private const AI_TASK_REFERENCE_TYPE = 'AiCore\\Domain\\Models\\AiTask';

    /** @return list<string> */
    public function entryIds(): array
    {
        $taskMorph = self::AI_TASK_REFERENCE_TYPE;

        OwnerAdmission::require('commerce.infrastructure.detectors.orphanconsumeentrydetector.entryIds');

        return ModelSnapshot::stringList(DB::table('bil_credit_entries as entry')
            ->where('entry.entry_type', 'consume')
            ->where('entry.reference_type', $taskMorph)
            ->whereNotExists(function (Builder $query): void {
                $query->select(DB::raw('1'))
                    ->from('ai_tasks as task')
                    ->whereColumn('task.id', 'entry.reference_id');
            })
            ->orderBy('entry.id')
            ->pluck('entry.id')->all());
    }
}
