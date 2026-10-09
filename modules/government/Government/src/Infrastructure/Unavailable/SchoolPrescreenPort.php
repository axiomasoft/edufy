<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\School\PrescreenPort;

/** A2.5: school capability is not available in the government service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolPrescreenPort implements PrescreenPort
{
    public function start(array $verification): array
    {
        throw new CapabilityUnavailable('government.school.prescreen_port.start', 'school', 'pending:C1.1');
    }
}
