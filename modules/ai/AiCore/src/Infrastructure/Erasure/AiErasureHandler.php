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
use AiCore\Domain\Models\PrivacyReviewResolution;
use LogicException;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class AiErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry|false|null $registry = null) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.erasure.aierasurehandler.erase');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \AiCore\Application\Ports\Platform\DataLifecycleRegistry::class)->forEachContext(operation: function () use ($subjectUserId): void {
            $school = app(TenantContext::class)->schoolId();
            $requests = app(ErasureReviewSource::class)->requests(studentId: $subjectUserId);
            if ($school !== null) {
                array_push($requests, ...app(TenantContext::class)->runPlatform(fn (): array => app(ErasureReviewSource::class)->requests(studentId: $subjectUserId)));
            }
            foreach ([KnowledgeMapEntry::class, AiRecommendation::class, AiLessonSummary::class] as $model) {
                $type = match ($model) {
                    KnowledgeMapEntry::class => 'knowledge',
                    AiRecommendation::class => 'recommendation',
                    AiLessonSummary::class => 'summary',
                };
                foreach ($model::query()->where('student_id', $subjectUserId)->where($type === 'knowledge' ? 'source_school_id' : 'school_id', app(TenantContext::class)->schoolId())->get() as $target) {
                    if ($requests === []) {
                        throw new LogicException('AI erasure requires a human-reviewed request.');
                    }
                    foreach ($requests as $request) {
                        if (! PrivacyReviewResolution::query()
                            ->where('episode_id', $request['id'])->where('student_id', $subjectUserId)->where('target_type', $type)
                            ->where('target_id', $target->getKey())->where('decision', 'tombstone')->exists()) {
                            throw new LogicException('AI erasure requires the pending human tombstone review.');
                        }
                    }
                }
            }
        });
        $counts = ['personal_artifacts_retained' => 0,

            'knowledge_map_deleted' => 0,
            'recommendations_deleted' => 0,
            'lesson_summaries_deleted' => 0,
            'payloads_anonymized' => 0,
            'crisis_events_retained' => 0,
            'primary_collections_deleted' => 0,
        ];

        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \AiCore\Application\Ports\Platform\DataLifecycleRegistry::class)->forEachContext(operation: function () use ($subjectUserId, $deadline, &$counts): void {
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new LogicException('Erasure time budget exhausted; retry.');
            }

            $school = app(TenantContext::class)->schoolId();
            $counts['personal_artifacts_retained'] += KnowledgeMapEntry::query()->where('student_id', $subjectUserId)->where('source_school_id', $school)->count()
                + AiRecommendation::query()->where('student_id', $subjectUserId)->where('school_id', $school)->count()
                + AiLessonSummary::query()->where('student_id', $subjectUserId)->where('school_id', $school)->count();
            // Human review already tombstoned or lawfully retained each artifact.
            // Keep skeleton IDs so existing educational references remain valid.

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
            retentionBasis: $counts['crisis_events_retained'] > 0 || $counts['personal_artifacts_retained'] > 0
                ? 'DP-08 §2.3: сохраняются reviewed skeleton/hold и кризис-события на срок privacy.crisis_event_retention_years.'
                : null,
        );
    }
}
