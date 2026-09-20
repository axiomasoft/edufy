<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class CrisisDetectionResult
{
    public function __construct(
        public bool $detected,
        public string $category,
        public float $confidence,
        public ?string $excerpt,
    ) {}
}
