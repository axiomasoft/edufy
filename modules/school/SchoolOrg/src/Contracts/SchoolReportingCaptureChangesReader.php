<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Reads committed SchoolOrg registry and academic structure capture markers and school roster. */
interface SchoolReportingCaptureChangesReader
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

    /**
     * @return list<array{school_id: string, is_active: bool}>
     */
    public function schools(?string $schoolId = null, ?string $afterSchoolId = null, int $limit = 128): array;
}
