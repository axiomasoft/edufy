<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Platform\RetentionDays;

/** A2.4: platform capability is not available in the commerce service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformRetentionDays implements RetentionDays
{
    public function days(string $key): int
    {
        throw new CapabilityUnavailable('commerce.platform.retention_days.days', 'platform', 'pending:commerce.platform.retention_days.days');
    }

    public function during(string $key, callable $operation): mixed
    {
        throw new CapabilityUnavailable('commerce.platform.retention_days.during', 'platform', 'pending:commerce.platform.retention_days.during');
    }
}
