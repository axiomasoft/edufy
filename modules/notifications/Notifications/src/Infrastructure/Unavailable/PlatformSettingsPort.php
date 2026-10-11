<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Outbox\ReadsPolicySnapshot;
use Notifications\Application\Ports\Platform\SettingsPort;

/** B4.1: local required policy snapshot. A fresh row is used without calling platform. */
final class PlatformSettingsPort implements SettingsPort
{
    use ReadsPolicySnapshot;
}
