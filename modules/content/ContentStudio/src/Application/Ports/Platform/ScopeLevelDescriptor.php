<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ScopeLevelDescriptor (owner: platform); disposition pending:B4.1 (A2.5). */
final readonly class ScopeLevelDescriptor
{
    public function __construct(
        public string $key,
        public int $precedence,
        public ?string $carrierTable,
    ) {}
}
