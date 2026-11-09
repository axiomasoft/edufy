<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Safety;

final readonly class RiskAssessment
{
    public function __construct(
        public bool $flagged,
        public ?string $category,
        public float $confidence,
    ) {}
}
