<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class WithdrawnSubjectActiveRunDetector
{
    /**
     * Non-terminal runs whose jrn_submissions subject withdrew the AI link (inv. 44).
     *
     * @return list<string>
     */
    public function taskIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.withdrawnsubjectactiverundetector.taskIds');

        return ModelSnapshot::stringList(DB::table('ai_tasks as task')
            ->whereIn('task.status', AiTaskDetectorSupport::ACTIVE_STATUSES)
            ->where('task.subject_type', 'jrn_submissions')
            ->whereNotNull('task.subject_id')
            ->whereExists(function (Builder $query): void {
                $query->select(DB::raw('1'))
                    ->from('jrn_submissions as submission')
                    ->whereColumn('submission.id', 'task.subject_id')
                    ->where(function (Builder $subject): void {
                        $subject->whereNull('submission.ai_task_id')
                            ->orWhereColumn('submission.ai_task_id', '<>', 'task.id');
                    });
            })
            ->orderBy('task.id')
            ->pluck('task.id')->all());
    }
}
