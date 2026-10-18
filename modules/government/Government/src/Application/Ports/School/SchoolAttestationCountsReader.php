<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** Local consumer copy of Journal/Contracts/SchoolAttestationCountsReader (owner: school); calls stay within the school owner boundary. */
interface SchoolAttestationCountsReader
{
    /** @return array{gia_participants_count: int, gia_passed_count: int} */
    public function counts(string $schoolId, string $academicYearId, string $yearStart, string $snapshotDate): array;
}
