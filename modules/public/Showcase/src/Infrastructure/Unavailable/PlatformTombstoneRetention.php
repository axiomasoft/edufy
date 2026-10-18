<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\Platform\TombstoneRetention;

/** A2.5: platform capability is not available in the public service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformTombstoneRetention implements TombstoneRetention
{
    public function purge(string $modelClass, string $settingKey, array $clearColumns, CarbonImmutable $at, ?callable $extraFilter = null): RetentionResult
    {
        throw new CapabilityUnavailable('public.platform.tombstone_retention.purge', 'platform', 'pending:public.platform.tombstone_retention.purge');
    }
}
