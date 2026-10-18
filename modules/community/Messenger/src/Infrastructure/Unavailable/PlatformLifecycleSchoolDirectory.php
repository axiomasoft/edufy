<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Platform\LifecycleSchoolDirectory;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('community.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:community.platform.lifecycle_school_directory.schoolIds');
    }
}
