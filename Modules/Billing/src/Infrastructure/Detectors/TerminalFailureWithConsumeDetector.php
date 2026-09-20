<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class TerminalFailureWithConsumeDetector
{
    private const AI_TASK_REFERENCE_TYPE = 'AiCore\\Domain\\Models\\AiTask';

    /** @return list<string> */
    public function taskIds(): array
    {
        $taskMorph = self::AI_TASK_REFERENCE_TYPE;

        return DB::table('ai_tasks as task')
            ->join('bil_credit_entries as entry', function ($join) use ($taskMorph): void {
                $join->on('entry.reference_id', '=', 'task.id')
                    ->where('entry.reference_type', '=', $taskMorph)
                    ->where('entry.entry_type', '=', 'consume');
            })
            ->whereIn('task.status', ['failed', 'cancelled', 'rejected'])
            ->orderBy('task.id')
            ->pluck('task.id')
            ->all();
    }
}
