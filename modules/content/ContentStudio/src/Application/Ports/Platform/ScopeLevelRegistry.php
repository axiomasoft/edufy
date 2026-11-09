<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ScopeLevelRegistry (owner: platform); requires the owning protocol configuration. */
interface ScopeLevelRegistry
{
    /** @return list<ScopeLevelDescriptor> */
    public function activeLevelsFor(string $resolver): array;
}
