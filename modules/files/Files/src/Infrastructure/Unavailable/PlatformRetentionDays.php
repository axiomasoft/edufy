<?php

declare(strict_types=1);

namespace Files\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Files\Application\Ports\Platform\RetentionDays;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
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
