<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\School\SanctionGate;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: school capability is not available in the academy service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolSanctionGate implements SanctionGate
{
    public function permitsFastTrack(string $userId): bool
    {
        throw new CapabilityUnavailable('academy.school.sanction_gate.permitsFastTrack', 'school', 'pending:academy.school.sanction_gate.permitsFastTrack');
    }
}
