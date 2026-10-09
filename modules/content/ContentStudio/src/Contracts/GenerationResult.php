<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class GenerationResult
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public ?string $externalRef,
        public ?string $storageRef,
        public array $metadata = [],
    ) {}
}
