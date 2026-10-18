<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    public function schoolIds(): iterable
    {
        throw new CapabilityUnavailable('ai.platform.lifecycle_school_directory.schoolIds', 'platform', 'pending:ai.platform.lifecycle_school_directory.schoolIds');
    }
}
