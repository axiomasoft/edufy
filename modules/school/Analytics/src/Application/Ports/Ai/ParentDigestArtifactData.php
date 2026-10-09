<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/ParentDigestArtifactData (owner: ai); disposition pending:C4.2 (A2.5). */
final readonly class ParentDigestArtifactData
{
    public function __construct(
        public ?string $studentId,
        public ?string $latestSummaryId,
        public ?string $latestRecommendationId,
    ) {}
}
