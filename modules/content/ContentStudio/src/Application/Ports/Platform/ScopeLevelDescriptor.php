<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ScopeLevelDescriptor (owner: platform); requires the owning protocol configuration. */
final readonly class ScopeLevelDescriptor
{
    public function __construct(
        public string $key,
        public int $precedence,
        public ?string $carrierTable,
    ) {}
}
