<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Platform\RetentionDays;

/** A2.5: platform capability is not available in the government service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformRetentionDays implements RetentionDays
{
    public function days(string $key): int
    {
        throw new CapabilityUnavailable('government.platform.retention_days.days', 'platform', 'pending:government.platform.retention_days.days');
    }

    public function during(string $key, callable $operation): mixed
    {
        throw new CapabilityUnavailable('government.platform.retention_days.during', 'platform', 'pending:government.platform.retention_days.during');
    }
}
