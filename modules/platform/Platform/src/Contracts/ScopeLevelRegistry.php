<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface ScopeLevelRegistry
{
    /** @return list<ScopeLevelDescriptor> */
    public function activeLevelsFor(string $resolver): array;
}
