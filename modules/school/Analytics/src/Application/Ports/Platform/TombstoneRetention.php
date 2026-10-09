<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Platform;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;

/** A2.5 consumer port (platform capability, pending:B4.2): tombstone purge of expired rows under platform retention settings and holds (replaces Platform TombstoneRetentionRunner) */
interface TombstoneRetention
{
    public function purge(string $modelClass, string $settingKey, array $clearColumns, CarbonImmutable $at, ?callable $extraFilter = null): RetentionResult;
}
