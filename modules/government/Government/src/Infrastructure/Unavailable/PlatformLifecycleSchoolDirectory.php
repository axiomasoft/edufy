<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('government.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:government.platform.lifecycle_school_directory.schoolIds');
    }
}
