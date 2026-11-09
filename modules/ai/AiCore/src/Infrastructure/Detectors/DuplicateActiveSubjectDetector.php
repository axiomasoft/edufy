<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final readonly class DuplicateActiveSubjectDetector
{
    /** @return list<string> */
    public function taskIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.duplicateactivesubjectdetector.taskIds');
        $duplicates = DB::table('ai_tasks')
            ->select(['agent_code', 'subject_type', 'subject_id'])
            ->whereIn('status', AiTaskDetectorSupport::ACTIVE_STATUSES)
            ->whereNotNull('subject_id')
            ->groupBy(['agent_code', 'subject_type', 'subject_id'])
            ->havingRaw('COUNT(*) > 1');

        return ModelSnapshot::stringList(DB::table('ai_tasks as task')
            ->joinSub($duplicates, 'duplicate', function (JoinClause $join): void {
                $join->on('duplicate.agent_code', '=', 'task.agent_code')
                    ->on('duplicate.subject_type', '=', 'task.subject_type')
                    ->on('duplicate.subject_id', '=', 'task.subject_id');
            })
            ->whereIn('task.status', AiTaskDetectorSupport::ACTIVE_STATUSES)
            ->orderBy('task.id')
            ->pluck('task.id')->all());
    }
}
