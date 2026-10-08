<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface SchoolAttestationCountsReader
{
    /** @return array{gia_participants_count: int, gia_passed_count: int} */
    public function counts(string $schoolId, string $academicYearId, string $yearStart, string $snapshotDate): array;
}
