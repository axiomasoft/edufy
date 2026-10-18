<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/LifecycleSchoolDirectory (owner: platform); owner protocol integration pending. */
interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
