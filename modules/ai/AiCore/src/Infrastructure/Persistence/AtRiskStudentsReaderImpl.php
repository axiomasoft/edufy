<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Persistence;

use AiCore\Contracts\AtRiskStudentsReader;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class AtRiskStudentsReaderImpl implements AtRiskStudentsReader
{
    public function countBelowThreshold(array $studentIds, float $threshold): int
    {
        if ($studentIds === []) {
            return 0;
        }

        /** @var list<object{student_id: string, avg_mastery: float}> $rows */
        OwnerAdmission::require('ai.infrastructure.persistence.atriskstudentsreaderimpl.countBelowThreshold');
        $rows = KnowledgeMapEntry::query()
            ->select(['student_id', DB::raw('AVG(mastery) as avg_mastery')])
            ->whereIn(column: 'student_id', values: $studentIds)
            ->groupBy('student_id')
            ->get()
            ->all();

        $atRisk = 0;
        foreach ($rows as $row) {
            if ((float) $row->avg_mastery < $threshold) {
                $atRisk++;
            }
        }

        return $atRisk;
    }
}
