<?php

declare(strict_types=1);

namespace Journal\Contracts;

/** Reads committed Journal attendance, mark, and GIA capture markers. */
interface JournalReportingCaptureChangesReader
{
    /**
     * @return list<array{
     *     epoch: string,
     *     cursor: string,
     *     ordinal: int,
     *     owner: string,
     *     dataset: string,
     *     operation: string,
     *     before_school_id: ?string,
     *     after_school_id: ?string,
     *     affected_school_ids: list<string>
     * }>
     */
    public function changesBetween(string $epoch, string $afterCursor, string $throughCursor, ?string $schoolId = null): array;
}
