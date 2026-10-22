<?php

declare(strict_types=1);

namespace Social\Infrastructure\Settings;

use Edufy\Outbox\ReadsPolicySnapshot;
use Social\Application\Ports\Platform\SettingsPort;

/** Local required policy snapshot. A fresh row is used without calling platform. */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
