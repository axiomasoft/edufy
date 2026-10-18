<?php

declare(strict_types=1);

namespace Files\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Files\Application\Ports\Platform\RetentionDays;

/** A2.4: platform capability is not available in the files service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformRetentionDays implements RetentionDays
{
    public function days(string $key): int
    {
        throw new CapabilityUnavailable('files.platform.retention_days.days', 'platform', 'pending:files.platform.retention_days.days');
    }

    public function during(string $key, callable $operation): mixed
    {
        throw new CapabilityUnavailable('files.platform.retention_days.during', 'platform', 'pending:files.platform.retention_days.during');
    }
}
