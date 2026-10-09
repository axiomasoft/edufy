<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: platform capability is not available in the academy service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('academy.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:B4.2');
    }
}
