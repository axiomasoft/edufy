<?php

declare(strict_types=1);

namespace Contingent\Contracts;

/** Read-only contract port exposing enrollment leave rows for attendance opportunity scans. */
interface EnrollmentLeaveSnapshotReader
{
    /**
     * @param  list<string>  $schoolEnrollmentIds
     * @param  callable(string): string  $formatInstant
     * @return list<array<string, string|null>>
     */
    public function readForWindow(
        string $schoolId,
        array $schoolEnrollmentIds,
        string $startsOn,
        string $endsOn,
        int $rowLimit,
        callable $formatInstant,
        string $overflowExceptionClass,
        string $overflowReason,
    ): array;
}
