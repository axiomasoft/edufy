<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/LifecycleSchoolDirectory (owner: platform); disposition pending:B4.2 (A2.4). */
interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
