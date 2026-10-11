<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/LifecycleSchoolDirectory (owner: platform); C1.1: implemented by Infrastructure/Lifecycle/SchoolOrgLifecycleDirectory (SchoolOrg of the same service). */
interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
