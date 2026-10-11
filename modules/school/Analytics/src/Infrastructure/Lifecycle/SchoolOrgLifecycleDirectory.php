<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Lifecycle;

use Analytics\Application\Ports\Platform\LifecycleSchoolDirectory;
use SchoolOrg\Contracts\SchoolLifecycleContexts;

/** C1.1 (after B4.2): the school list comes from SchoolOrg of the same school service, not from the platform. */
final readonly class SchoolOrgLifecycleDirectory implements LifecycleSchoolDirectory
{
    public function __construct(private SchoolLifecycleContexts $schools) {}

    public function schoolIds(): iterable
    {
        return $this->schools->schoolIds();
    }
}
