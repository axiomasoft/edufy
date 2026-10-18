<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Platform\RetentionDays;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: platform capability is not available in the content service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformRetentionDays implements RetentionDays
{
    public function days(string $key): int
    {
        throw new CapabilityUnavailable('content.platform.retention_days.days', 'platform', 'pending:content.platform.retention_days.days');
    }

    public function during(string $key, callable $operation): mixed
    {
        throw new CapabilityUnavailable('content.platform.retention_days.during', 'platform', 'pending:content.platform.retention_days.during');
    }
}
