<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/CrisisDetectionResult (owner: ai); owner integration pending. */
final readonly class CrisisDetectionResult
{
    public function __construct(
        public bool $detected,
        public string $category,
        public float $confidence,
        public ?string $excerpt,
    ) {}
}
