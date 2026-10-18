<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\School\PrescreenPort;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: school capability is not available in the academy service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolPrescreenPort implements PrescreenPort
{
    public function start(array $verification): array
    {
        throw new CapabilityUnavailable('academy.school.prescreen_port.start', 'school', 'pending:academy.school.prescreen_port.start');
    }
}
