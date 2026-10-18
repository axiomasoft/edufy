<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Outbox\ReadsPolicySnapshot;
use Journal\Application\Ports\Platform\SettingsPort;

/** local required policy snapshot. A fresh row is used without calling platform. */
final class PlatformSettingsPort implements SettingsPort
{
    use ReadsPolicySnapshot;
}
