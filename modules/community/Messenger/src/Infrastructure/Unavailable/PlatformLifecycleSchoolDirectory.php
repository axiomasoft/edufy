<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Platform\LifecycleSchoolDirectory;

/** A2.5: platform capability is not available in the community service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('community.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:community.platform.lifecycle_school_directory.schoolIds');
    }
}
