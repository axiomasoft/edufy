<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Settings;

use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Outbox\ReadsPolicySnapshot;

/** local required policy snapshot. A fresh row is used without calling platform. */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
