<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: platform capability is not available in the ai service until pending:D2.1; every call throws before any SQL/IO. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('ai.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:ai.platform.lifecycle_school_directory.schoolIds');
    }
}
