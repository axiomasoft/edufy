<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Settings;

use Edufy\Outbox\ReadsPolicySnapshot;
use Marketplace\Application\Ports\Platform\SettingsPort;

/** local required policy snapshot. A fresh row is used without calling platform. */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;

    /** Same minimum_key as the canonical Platform catalog; never inferred from key suffixes. */
    private function snapshotMinimumKeys(): array
    {
        return ['privacy.mkt_live_recording_retention_days' => 'privacy.mkt_live_recording_floor_days'];
    }
}
