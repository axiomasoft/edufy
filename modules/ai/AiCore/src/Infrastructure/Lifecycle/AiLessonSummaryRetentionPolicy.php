<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Models\AiLessonSummary;

final readonly class AiLessonSummaryRetentionPolicy extends DerivedArtifactsRetentionPolicy
{
    public function model(): string
    {
        return AiLessonSummary::class;
    }
}
