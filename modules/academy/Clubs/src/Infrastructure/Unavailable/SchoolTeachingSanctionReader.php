<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\School\TeachingSanctionReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: school capability is not available in the academy service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolTeachingSanctionReader implements TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        throw new CapabilityUnavailable('academy.school.teaching_sanction_reader.hasNoActiveTeachingSanction', 'school', 'pending:academy.school.teaching_sanction_reader.hasNoActiveTeachingSanction');
    }
}
