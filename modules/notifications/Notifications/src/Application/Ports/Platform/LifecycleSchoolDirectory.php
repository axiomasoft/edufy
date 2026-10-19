<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/LifecycleSchoolDirectory (owner: platform); availability follows the configured owner protocol. */
interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
