<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Settings;

use Edufy\Outbox\ReadsPolicySnapshot;
use Marketplace\Application\Ports\Platform\SettingsPort;

/** local required policy snapshot. A fresh row is used without calling platform. */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
