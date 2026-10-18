<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('notifications.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:notifications.platform.lifecycle_school_directory.schoolIds');
    }
}
