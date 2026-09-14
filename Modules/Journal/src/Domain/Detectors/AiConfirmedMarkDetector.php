<?php

declare(strict_types=1);

namespace Journal\Domain\Detectors;

use Journal\Contracts\JournalException;
use Journal\Domain\Models\Mark;
use Platform\Contracts\TenantContext;

final readonly class AiConfirmedMarkDetector
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * @return list<string> AI-origin mark IDs that cannot be attested before P8 provides `ai_tasks`.
     *
     * AiCore owns `ai_tasks`; until that contour exists, no `ai_confirmed` mark is provable.
     * The P8 adapter replaces this conservative query with a confirmed-task join.
     */
    public function markIds(): array
    {
        $this->tenant->schoolId() ?? throw new JournalException('Нужен контекст школы.');

        return Mark::query()
            ->where('jrn_marks.source', 'ai_confirmed')
            ->orderBy('jrn_marks.id')
            ->pluck('jrn_marks.id')
            ->all();
    }
}
