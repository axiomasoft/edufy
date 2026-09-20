<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Platform\Domain\Models\ModelSnapshot;

final readonly class UnconfirmedDomainAttestationDetector
{
    /** @return list<string> */
    public function markIds(): array
    {
        return ModelSnapshot::stringList(Mark::query()
            ->from('jrn_marks as mark')
            ->whereNotNull('mark.ai_task_id')
            ->where('mark.source', 'ai_confirmed')
            ->whereNotExists(function (Builder $query): void {
                $query->select(DB::raw('1'))
                    ->from('ai_tasks as task')
                    ->whereColumn('task.id', 'mark.ai_task_id')
                    ->whereIn('task.status', AiTaskDetectorSupport::ATTESTED_STATUSES);
            })
            ->orderBy('mark.id')
            ->pluck('mark.id')
            ->all());
    }

    /** @return list<string> */
    public function submissionIds(): array
    {
        return ModelSnapshot::stringList(Submission::query()
            ->from('jrn_submissions as submission')
            ->where('submission.status', 'returned')
            ->whereNotNull('submission.ai_task_id')
            ->whereNotExists(function (Builder $query): void {
                $query->select(DB::raw('1'))
                    ->from('ai_tasks as task')
                    ->whereColumn('task.id', 'submission.ai_task_id')
                    ->where('task.status', 'completed');
            })
            ->orderBy('submission.id')
            ->pluck('submission.id')
            ->all());
    }
}
