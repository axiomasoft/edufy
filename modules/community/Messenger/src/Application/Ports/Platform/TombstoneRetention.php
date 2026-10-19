<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Platform;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;

/** Platform consumer port (owning protocol unavailable): tombstone purge of expired rows under platform retention settings and holds (replaces Platform TombstoneRetentionRunner) */
interface TombstoneRetention
{
    public function purge(string $modelClass, string $settingKey, array $clearColumns, CarbonImmutable $at, ?callable $extraFilter = null): RetentionResult;
}
