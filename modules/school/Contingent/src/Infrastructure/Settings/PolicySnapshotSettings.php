<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Settings;

use Contingent\Application\Ports\Platform\SettingsPort;
use Edufy\Outbox\ReadsPolicySnapshot;

/** local required policy snapshot. A fresh row is used without calling platform. */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
