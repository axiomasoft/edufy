<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface LifecycleSchoolDirectory
{
    /** @return iterable<string> */
    public function schoolIds(): iterable;
}
