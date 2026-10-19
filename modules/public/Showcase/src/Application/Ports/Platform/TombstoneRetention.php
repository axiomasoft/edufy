<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Platform;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;

/** Consumer port for platform retention (owning protocol not configured): tombstone purge of expired rows under platform retention settings and holds (replaces Platform TombstoneRetentionRunner) */
interface TombstoneRetention
{
    public function purge(string $modelClass, string $settingKey, array $clearColumns, CarbonImmutable $at, ?callable $extraFilter = null): RetentionResult;
}
