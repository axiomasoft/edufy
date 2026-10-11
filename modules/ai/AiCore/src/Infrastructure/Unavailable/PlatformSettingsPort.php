<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\SettingsPort;
use Edufy\Outbox\ReadsPolicySnapshot;

/** B4.1: local required policy snapshot. A fresh row is used without calling platform. */
final class PlatformSettingsPort implements SettingsPort
{
    use ReadsPolicySnapshot;
}
