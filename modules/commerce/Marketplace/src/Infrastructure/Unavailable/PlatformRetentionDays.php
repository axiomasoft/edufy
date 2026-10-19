<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Platform\RetentionDays;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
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
