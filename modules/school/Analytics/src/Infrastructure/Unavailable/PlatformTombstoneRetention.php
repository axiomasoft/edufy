<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Platform\TombstoneRetention;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: platform capability is not available in the school service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformTombstoneRetention implements TombstoneRetention
{
    public function purge(string $modelClass, string $settingKey, array $clearColumns, CarbonImmutable $at, ?callable $extraFilter = null): RetentionResult
    {
        throw new CapabilityUnavailable('school.platform.tombstone_retention.purge', 'platform', 'pending:school.platform.tombstone_retention.purge');
    }
}
