<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class ParentDigestArtifactData
{
    public function __construct(
        public ?string $studentId,
        public ?string $latestSummaryId,
        public ?string $latestRecommendationId,
    ) {}
}
