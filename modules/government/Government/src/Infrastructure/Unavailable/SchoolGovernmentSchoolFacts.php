<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\School\GovernmentSchoolFacts;

/** A2.5: school capability is not available in the government service until pending:C1.2; every call throws before any SQL/IO. */
final class SchoolGovernmentSchoolFacts implements GovernmentSchoolFacts
{
    public function dailyFacts(string $schoolId, string $day): array
    {
        throw new CapabilityUnavailable('government.school.government_school_facts.dailyFacts', 'school', 'pending:C1.2');
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        throw new CapabilityUnavailable('government.school.government_school_facts.academicYearOn', 'school', 'pending:C1.2');
    }

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        throw new CapabilityUnavailable('government.school.government_school_facts.contingentCounts', 'school', 'pending:C1.2');
    }

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        throw new CapabilityUnavailable('government.school.government_school_facts.reportCounts', 'school', 'pending:C1.2');
    }
}
