<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\School\PrescreenPort;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class SchoolPrescreenPort implements PrescreenPort
{
    public function start(array $verification): array
    {
        throw new CapabilityUnavailable('commerce.school.prescreen_port.start', 'school', 'pending:commerce.school.prescreen_port.start');
    }
}
