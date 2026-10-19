<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\School\TeachingSanctionReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class SchoolTeachingSanctionReader implements TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        throw new CapabilityUnavailable('academy.school.teaching_sanction_reader.hasNoActiveTeachingSanction', 'school', 'pending:academy.school.teaching_sanction_reader.hasNoActiveTeachingSanction');
    }
}
