<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ScopeLevelRegistry (owner: platform); disposition pending:B4.1 (A2.5). */
interface ScopeLevelRegistry
{
    /** @return list<ScopeLevelDescriptor> */
    public function activeLevelsFor(string $resolver): array;
}
