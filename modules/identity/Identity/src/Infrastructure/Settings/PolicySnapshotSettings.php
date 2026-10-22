<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Settings;

use Edufy\Outbox\ReadsPolicySnapshot;
use Identity\Application\Ports\Platform\SettingsPort;

/** Local required policy snapshot. A fresh row is used without calling platform. */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
