<?php

declare(strict_types=1);

namespace Platform\Contracts;

final readonly class ScopeLevelDescriptor
{
    public function __construct(
        public string $key,
        public int $precedence,
        public ?string $carrierTable,
    ) {}
}
