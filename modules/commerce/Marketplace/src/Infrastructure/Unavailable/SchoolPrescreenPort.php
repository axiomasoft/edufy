<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\School\PrescreenPort;

/** A2.4: school capability is not available in the commerce service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolPrescreenPort implements PrescreenPort
{
    public function start(array $verification): array
    {
        throw new CapabilityUnavailable('commerce.school.prescreen_port.start', 'school', 'pending:commerce.school.prescreen_port.start');
    }
}
