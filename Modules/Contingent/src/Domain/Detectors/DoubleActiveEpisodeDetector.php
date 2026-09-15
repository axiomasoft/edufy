<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class DoubleActiveEpisodeDetector
{
    /** @return list<string> */
    public function ids(): array
    {
        $duplicates = DB::table('idt_school_enrollments')
            ->select(['student_id', 'school_id'])
            ->whereIn('status', ['active', 'academic_leave'])
            ->groupBy(['student_id', 'school_id'])
            ->havingRaw('COUNT(*) > 1');

        return DB::table('idt_school_enrollments as episode')
            ->joinSub($duplicates, 'duplicate', function ($join): void {
                $join->on('duplicate.student_id', '=', 'episode.student_id')
                    ->on('duplicate.school_id', '=', 'episode.school_id');
            })
            ->whereIn('episode.status', ['active', 'academic_leave'])
            ->orderBy('episode.id')
            ->pluck('episode.id')
            ->all();
    }
}
