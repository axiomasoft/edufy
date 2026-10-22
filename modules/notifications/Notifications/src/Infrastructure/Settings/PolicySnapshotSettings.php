<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Settings;

use Edufy\Outbox\ReadsPolicySnapshot;
use Notifications\Application\Ports\Platform\SettingsPort;

/** Local required policy snapshot. A fresh row is used without calling platform. */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
