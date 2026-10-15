<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Settings;

use Clubs\Application\Ports\Platform\SettingsPort;
use Edufy\Outbox\ReadsPolicySnapshot;

/**
 * C3.1: Clubs settings (self-enrolment, parent approval, prescreen hold) come from the local Platform policy snapshot
 * (B4.1 carrier_policy_snapshot); a missing or stale snapshot is pulled through platform.settings.snapshot and fails
 * closed when Platform cannot answer.
 */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
