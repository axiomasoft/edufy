<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Models\AiRecommendation;

final readonly class AiRecommendationRetentionPolicy extends DerivedArtifactsRetentionPolicy
{
    public function model(): string
    {
        return AiRecommendation::class;
    }
}
