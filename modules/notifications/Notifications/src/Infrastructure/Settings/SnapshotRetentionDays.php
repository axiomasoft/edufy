<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Settings;

use Edufy\Outbox\RetentionDayAlias;
use Edufy\Runtime\CapabilityUnavailable;
use LogicException;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Application\Ports\Platform\SettingsPort;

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
        throw new CapabilityUnavailable('notifications.platform.retention_days.during', 'platform', 'pending:notifications.platform.retention_days.during');
    }
}
