<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Settings;

use ContentStudio\Application\Ports\Platform\RetentionDays;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use Edufy\Outbox\RetentionDayAlias;
use Edufy\Runtime\CapabilityUnavailable;
use LogicException;

/** Day settings use snapshot aliases; other units retain their canonical keys and semantics. */
final readonly class SnapshotRetentionDays implements RetentionDays
{
    public function __construct(private SettingsPort $settings) {}

    public function days(string $key): int
    {
        $value = $this->settings->resolve(key: RetentionDayAlias::forKey($key));
        if (! is_int($value) || $value <= 0) {
            throw new LogicException("Retention requires a finite positive number: {$key}");
        }

        return $value;
    }

    public function during(string $key, callable $operation): mixed
    {
        // A snapshot alone cannot hold the owner's policy locks across irreversible provider I/O.
        throw new CapabilityUnavailable('content.platform.retention_days.during', 'platform', 'pending:content.platform.retention_days.during');
    }
}
