<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Erasure;

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiPrimaryCollection;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use LogicException;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;
use Platform\Domain\Models\ModelSnapshot;

final readonly class AiErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = [
            'knowledge_map_deleted' => 0,
            'recommendations_deleted' => 0,
            'lesson_summaries_deleted' => 0,
            'payloads_anonymized' => 0,
            'crisis_events_retained' => 0,
            'primary_collections_deleted' => 0,
        ];

        $this->registry->forEachContext(operation: function () use ($subjectUserId, $deadline, &$counts): void {
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new LogicException('Erasure time budget exhausted; retry.');
            }

            $counts['knowledge_map_deleted'] += ModelSnapshot::intFromScalar(
                KnowledgeMapEntry::query()
                    ->where('student_id', $subjectUserId)
                    ->delete(),
            );

            $counts['recommendations_deleted'] += ModelSnapshot::intFromScalar(
                AiRecommendation::query()
                    ->where('student_id', $subjectUserId)
                    ->delete(),
            );

            $counts['lesson_summaries_deleted'] += ModelSnapshot::intFromScalar(
                AiLessonSummary::query()
                    ->where('student_id', $subjectUserId)
                    ->delete(),
            );

            $counts['payloads_anonymized'] += AiTaskPayload::query()
                ->where('student_id', $subjectUserId)
                ->update([
                    'student_id' => null,
                    'input' => '{}',
                    'output' => '{}',
                ]);

            $taskIds = AiTask::query()
                ->where('student_id', $subjectUserId)
                ->pluck('id');

            $counts['payloads_anonymized'] += AiTaskPayload::query()
                ->whereIn('ai_task_id', $taskIds)
                ->whereNull('student_id')
                ->update(['input' => '{}', 'output' => '{}']);

            $counts['primary_collections_deleted'] += ModelSnapshot::intFromScalar(
                AiPrimaryCollection::query()
                    ->where('student_id', $subjectUserId)
                    ->delete(),
            );

            $counts['crisis_events_retained'] = AiCrisisEvent::query()
                ->where('student_id', $subjectUserId)
                ->count();
        });

        return new ErasureReport(
            action: 'anonymize',
            counts: $counts,
            retentionBasis: $counts['crisis_events_retained'] > 0
                ? 'DP-08 §2.3: кризис-события удерживаются на срок privacy.crisis_event_retention_years.'
                : null,
        );
    }
}
