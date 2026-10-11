<?php

declare(strict_types=1);

namespace Journal\Domain\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Mark;

final readonly class AiConfirmedMarkDetector
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * @return list<string> AI-origin marks whose ai_task_id is missing or not attested by AiCore.
     */
    public function markIds(): array
    {
        $schoolId = $this->tenant->key()->storedId() ?? throw new JournalException('Нужен контекст школы.');

        $withoutTask = Mark::query()
            ->where('jrn_marks.source', 'ai_confirmed')
            ->whereNull('jrn_marks.ai_task_id')
            ->pluck('jrn_marks.id');

        $unattested = Mark::query()
            ->where('jrn_marks.source', 'ai_confirmed')
            ->whereNotNull('jrn_marks.ai_task_id')
            ->whereNotExists(function (Builder $query) use ($schoolId): void {
                $query->select(DB::raw('1'))
                    ->from('ai_tasks')
                    ->whereColumn('ai_tasks.id', 'jrn_marks.ai_task_id')
                    ->where('ai_tasks.school_id', $schoolId)
                    ->whereIn('ai_tasks.status', ['confirmed', 'completed']);
            })
            ->pluck('jrn_marks.id');

        return ModelSnapshot::stringList($withoutTask->merge($unattested)->sort()->values()->all());
    }
}
