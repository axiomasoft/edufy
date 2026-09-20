<?php

declare(strict_types=1);

namespace Journal\Domain\Detectors;

use Journal\Contracts\JournalException;
use Journal\Domain\Models\Mark;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class MarkScaleMismatchDetector
{
    public function __construct(private TenantContext $tenant) {}

    /** @return list<string> Mark IDs whose denormalized scale differs from their teaching. */
    public function markIds(): array
    {
        $schoolId = $this->tenant->schoolId() ?? throw new JournalException('Нужен контекст школы.');

        return ModelSnapshot::stringList(Mark::query()
            ->join('idt_class_subjects as subject', 'subject.id', '=', 'jrn_marks.class_subject_id')
            ->where('subject.school_id', $schoolId)
            ->whereColumn('jrn_marks.scale_id', '!=', 'subject.scale_id')
            ->orderBy('jrn_marks.id')
            ->pluck('jrn_marks.id')
            ->all());
    }
}
