<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Persistence;

use AiCore\Contracts\ParentDigestArtifactData;
use AiCore\Contracts\ParentDigestArtifactReader;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Composition\OwnerAdmission;

final readonly class ParentDigestArtifactReaderImpl implements ParentDigestArtifactReader
{
    public function forTask(string $taskId, string $agentCode): ParentDigestArtifactData
    {
        OwnerAdmission::require('ai.infrastructure.persistence.parentdigestartifactreaderimpl.forTask');
        $task = AiTask::query()->find($taskId);
        if ($task === null) {
            return new ParentDigestArtifactData(studentId: null, latestSummaryId: null, latestRecommendationId: null);
        }

        $latestSummaryId = null;
        $latestRecommendationId = null;

        if ($agentCode === 'lesson_summary') {
            $latestSummaryId = AiLessonSummary::query()
                ->where(column: 'ai_task_id', operator: '=', value: $taskId)
                ->orderByDesc(column: 'created_at')
                ->value(column: 'id');
        }

        if ($agentCode === 'recommendations') {
            $latestRecommendationId = AiRecommendation::query()
                ->where(column: 'ai_task_id', operator: '=', value: $taskId)
                ->orderByDesc(column: 'created_at')
                ->value(column: 'id');
        }

        return new ParentDigestArtifactData(
            studentId: $task->student_id,
            latestSummaryId: is_string($latestSummaryId) ? $latestSummaryId : null,
            latestRecommendationId: is_string($latestRecommendationId) ? $latestRecommendationId : null,
        );
    }
}
