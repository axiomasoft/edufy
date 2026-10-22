<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Settings;

use Clubs\Application\Ports\Platform\SettingsPort;
use Edufy\Outbox\ReadsPolicySnapshot;

/**
 * Clubs settings (self-enrolment, parent approval, prescreen hold) come from the local Platform policy snapshot
 * (carrier_policy_snapshot); a missing or stale snapshot is pulled through platform.settings.snapshot_v2 and fails
 * closed when Platform cannot answer.
 */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
