<?php

declare(strict_types=1);

namespace Journal\Domain\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Query\JoinClause;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Mark;

final readonly class FinalizedTermInputDriftDetector
{
    public function __construct(private TenantContext $tenant) {}

    /** @return list<string> Finalized root term marks with inputs recorded afterwards. */
    public function markIds(): array
    {
        $schoolId = $this->tenant->key()->storedId() ?? throw new JournalException('Нужен контекст школы.');

        return ModelSnapshot::stringList(Mark::query()
            ->join('jrn_marks as input', function (JoinClause $join) use ($schoolId): void {
                $join->on('input.student_id', '=', 'jrn_marks.student_id')
                    ->on('input.class_subject_id', '=', 'jrn_marks.class_subject_id')
                    ->on('input.term_id', '=', 'jrn_marks.term_id')
                    ->where('input.school_id', $schoolId)
                    ->whereIn('input.mark_kind', ['current', 'homework', 'test', 'quiz'])
                    ->whereColumn('input.created_at', '>', 'jrn_marks.created_at');
            })
            ->where('jrn_marks.mark_kind', 'term')
            ->whereNull('jrn_marks.corrects_mark_id')
            ->distinct()
            ->orderBy('jrn_marks.id')
            ->pluck('jrn_marks.id')
            ->all());
    }
}
