<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Outbox\ReadsPolicySnapshot;
use Government\Application\Ports\Platform\SettingsPort;

/** Local required policy snapshot. A fresh row is used without calling platform. */
final class PlatformSettingsPort implements SettingsPort
{
    use ReadsPolicySnapshot;
}
