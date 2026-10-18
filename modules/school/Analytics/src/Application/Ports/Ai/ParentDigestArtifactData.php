<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/ParentDigestArtifactData (owner: ai); owning AI protocol pending. */
final readonly class ParentDigestArtifactData
{
    public function __construct(
        public ?string $studentId,
        public ?string $latestSummaryId,
        public ?string $latestRecommendationId,
    ) {}
}
