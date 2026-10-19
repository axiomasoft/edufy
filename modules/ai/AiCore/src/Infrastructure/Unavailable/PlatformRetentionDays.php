<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\RetentionDays;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformRetentionDays implements RetentionDays
{
    public function days(string $key): int
    {
        throw new CapabilityUnavailable('ai.platform.retention_days.days', 'platform', 'pending:ai.platform.retention_days.days');
    }

    public function during(string $key, callable $operation): mixed
    {
        throw new CapabilityUnavailable('ai.platform.retention_days.during', 'platform', 'pending:ai.platform.retention_days.during');
    }
}
