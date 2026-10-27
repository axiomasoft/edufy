<?php

declare(strict_types=1);

namespace Contingent\Contracts;

/** Explicit partial observations only; never publishes facts or verifies an opening baseline. */
interface ContingentSourceCheckpoints
{
    /**
     * Requires the matching school tenant; rejects invalid intervals and truncated scans.
     *
     * @return array{school_id: string, period_from: string, period_to: string, source_revision: string, completeness: 'partial', row_counts: array{school_enrollments: int, class_enrollments: int, staff: int}, gaps: list<string>}
     */
    public function observe(string $schoolId, string $from, string $to, int $rowLimit = 10000): array;
}
