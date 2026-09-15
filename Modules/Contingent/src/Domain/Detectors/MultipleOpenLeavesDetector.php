<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class MultipleOpenLeavesDetector
{
    /** @return list<string> */
    public function enrollmentIds(): array
    {
        return DB::table('idt_enrollment_leaves')
            ->select('enrollment_id')
            ->whereNull('ended_at')
            ->groupBy('enrollment_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('enrollment_id')
            ->pluck('enrollment_id')
            ->all();
    }
}
