<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\School\PrescreenPort;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class SchoolPrescreenPort implements PrescreenPort
{
    public function start(array $verification): array
    {
        throw new CapabilityUnavailable('content.school.prescreen_port.start', 'school', 'pending:content.school.prescreen_port.start');
    }
}
