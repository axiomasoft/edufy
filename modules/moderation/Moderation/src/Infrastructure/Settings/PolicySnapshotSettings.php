<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Settings;

use Edufy\Outbox\ReadsPolicySnapshot;
use Moderation\Application\Ports\Platform\SettingsPort;

/**
 * moderation settings (held queue SLA, appeal window, pending snapshot TTL) come from the local Platform policy
 * snapshot (carrier_policy_snapshot); a missing or stale snapshot is pulled through platform.settings.snapshot_v2 and
 * fails closed when Platform cannot answer.
 */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
