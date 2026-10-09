<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\School\SchoolData;
use Clubs\Application\Ports\School\SchoolReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: school capability is not available in the academy service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolSchoolReader implements SchoolReader
{
    public function get(string $schoolId): ?SchoolData
    {
        throw new CapabilityUnavailable('academy.school.school_reader.get', 'school', 'pending:C1.1');
    }
}
