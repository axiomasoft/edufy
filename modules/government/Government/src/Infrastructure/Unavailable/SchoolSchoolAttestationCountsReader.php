<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\School\SchoolAttestationCountsReader;

/** A2.5: school capability is not available in the government service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolSchoolAttestationCountsReader implements SchoolAttestationCountsReader
{
    public function counts(string $schoolId, string $academicYearId, string $yearStart, string $snapshotDate): array
    {
        throw new CapabilityUnavailable('government.school.school_attestation_counts_reader.counts', 'school', 'pending:C1.1');
    }
}
