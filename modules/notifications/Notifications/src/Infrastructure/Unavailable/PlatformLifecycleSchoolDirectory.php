<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;

/** A2.4: platform capability is not available in the notifications service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('notifications.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:notifications.platform.lifecycle_school_directory.schoolIds');
    }
}
