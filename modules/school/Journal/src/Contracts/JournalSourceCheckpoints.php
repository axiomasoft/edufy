<?php

declare(strict_types=1);

namespace Journal\Contracts;

/** Explicit partial observations only; never publishes facts or attests historical completeness. */
interface JournalSourceCheckpoints
{
    /**
     * Requires the matching school tenant; rejects invalid dates and truncated scans.
     *
     * @return array{school_id: string, period_from: string, period_to: string, source_revision: string, completeness: 'partial', row_counts: array{attendance: int, marks: int}, gaps: list<string>}
     */
    public function observe(string $schoolId, string $day, int $rowLimit = 10000): array;
}
