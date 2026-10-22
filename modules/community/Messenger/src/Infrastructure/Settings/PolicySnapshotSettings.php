<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Settings;

use Edufy\Outbox\ReadsPolicySnapshot;
use Messenger\Application\Ports\Platform\SettingsPort;

/** Local required policy snapshot. A fresh row is used without calling platform. */
final class PolicySnapshotSettings implements SettingsPort
{
    use ReadsPolicySnapshot;
}
