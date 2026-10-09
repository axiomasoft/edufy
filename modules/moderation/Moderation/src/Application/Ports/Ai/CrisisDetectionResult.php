<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/CrisisDetectionResult (owner: ai); disposition pending:C4.2 (A2.4). */
final readonly class CrisisDetectionResult
{
    public function __construct(
        public bool $detected,
        public string $category,
        public float $confidence,
        public ?string $excerpt,
    ) {}
}
