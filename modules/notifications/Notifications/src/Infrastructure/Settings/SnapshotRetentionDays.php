<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Settings;

use Edufy\Runtime\CapabilityUnavailable;
use LogicException;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Application\Ports\Platform\SettingsPort;

/** Current catalog keys and units are preserved; freshness and floors belong to SettingsPort. */
final readonly class SnapshotRetentionDays implements RetentionDays
{
    public function __construct(private SettingsPort $settings) {}

    public function days(string $key): int
    {
        $value = $this->settings->resolve(key: $key);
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
