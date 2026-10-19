<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\Platform\SettingsPort;
use Edufy\Outbox\ReadsPolicySnapshot;

/** Local required policy snapshot. A fresh row is used without calling platform. */
final class PlatformSettingsPort implements SettingsPort
{
    use ReadsPolicySnapshot;
}
