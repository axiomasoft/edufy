<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** A2.5 consumer port (school capability, pending:C1.2): local copy of school-owned Analytics/Contracts/GovernmentSchoolFacts: daily dashboard facts and annual contingent counts (Government no longer queries school tables) */
interface GovernmentSchoolFacts
{
    public function dailyFacts(string $schoolId, string $day): array;

    public function academicYearOn(string $schoolId, string $date): ?array;

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array;

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array;
}
