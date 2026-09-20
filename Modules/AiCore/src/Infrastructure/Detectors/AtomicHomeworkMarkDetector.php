<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Platform\Domain\Models\ModelSnapshot;

final readonly class AtomicHomeworkMarkDetector
{
    /** @return list<string> Returned submissions missing mark_id. */
    public function submissionIds(): array
    {
        return ModelSnapshot::stringList(Submission::query()
            ->where('status', 'returned')
            ->whereNull('mark_id')
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }

    /** @return list<string> ai_confirmed marks whose submission pair is broken. */
    public function markIds(): array
    {
        return ModelSnapshot::stringList(Mark::query()
            ->from('jrn_marks as mark')
            ->where('mark.source', 'ai_confirmed')
            ->where(function (EloquentBuilder $query): void {
                $query->whereNull('mark.submission_id')
                    ->orWhereNotExists(function (QueryBuilder $submission): void {
                        $submission->select(DB::raw('1'))
                            ->from('jrn_submissions as submission')
                            ->whereColumn('submission.id', 'mark.submission_id')
                            ->where('submission.status', 'returned')
                            ->whereColumn('submission.mark_id', 'mark.id')
                            ->whereColumn('submission.ai_task_id', 'mark.ai_task_id');
                    });
            })
            ->orderBy('mark.id')
            ->pluck('mark.id')
            ->all());
    }
}
