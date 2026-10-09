<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\School\SchoolMinistryDenormWriter;

/** A2.5: school capability is not available in the government service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolSchoolMinistryDenormWriter implements SchoolMinistryDenormWriter
{
    public function updateMinistry(string $schoolId, string $ministryId): void
    {
        throw new CapabilityUnavailable('government.school.school_ministry_denorm_writer.updateMinistry', 'school', 'pending:C1.1');
    }
}
