<?php

declare(strict_types=1);

namespace Government\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/LifecycleSchoolDirectory (owner: platform); disposition pending:B4.2 (A2.5). */
interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
