<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class PublishedWithoutEntitlementDetector
{
    /** @return list<string> */
    public function recommendationIds(): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.detectors.publishedwithoutentitlementdetector.recommendationIds');
        return ModelSnapshot::stringList(DB::table('ai_recommendations as recommendation')
            ->join('ai_agents as agent', function (JoinClause $join): void {
                $join->where('agent.code', '=', 'recommendations');
            })
            ->where('recommendation.status', 'published')
            ->where(function (Builder $query): void {
                $query->where('agent.is_active', false)
                    ->orWhere('agent.default_enabled', false);
            })
            ->orderBy('recommendation.id')
            ->pluck('recommendation.id')->all());
    }

    /** @return list<string> */
    public function lessonSummaryIds(): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.detectors.publishedwithoutentitlementdetector.lessonSummaryIds');
        return ModelSnapshot::stringList(DB::table('ai_lesson_summaries as summary')
            ->join('ai_agents as agent', function (JoinClause $join): void {
                $join->where('agent.code', '=', 'lesson_summary');
            })
            ->where('summary.visibility_status', 'published')
            ->where(function (Builder $query): void {
                $query->where('agent.is_active', false)
                    ->orWhere('agent.default_enabled', false);
            })
            ->orderBy('summary.id')
            ->pluck('summary.id')
            ->all());
    }
}
