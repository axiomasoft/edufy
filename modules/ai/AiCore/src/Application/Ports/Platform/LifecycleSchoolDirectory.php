<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/LifecycleSchoolDirectory (owner: platform); disposition pending:D2.1 (A2.4). */
interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
