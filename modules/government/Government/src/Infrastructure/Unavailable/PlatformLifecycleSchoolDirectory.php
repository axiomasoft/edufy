<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;

/** A2.5: platform capability is not available in the government service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('government.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:government.platform.lifecycle_school_directory.schoolIds');
    }
}
