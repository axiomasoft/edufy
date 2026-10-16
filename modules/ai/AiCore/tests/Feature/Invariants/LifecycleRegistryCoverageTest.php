<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiPrimaryCollection;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\RetentionPolicy;

// C4.2: verifies actual owning declarations. Platform traversal/purge/erasure delivery remains D2.1.
uses()->group('AiCoreInvariants');

describe('AiCoreInvariants D53 native lifecycle declarations', function (): void {
    it('declares retention and erasure for every existing AiCore personal-data model', function (): void {
        $registry = app(LocalLifecycleRegistry::class);
        $snapshot = $registry->snapshot();
        $models = [
            KnowledgeMapEntry::class,
            AiRecommendation::class,
            AiLessonSummary::class,
            AiCrisisEvent::class,
            AiTaskPayload::class,
            AiPrimaryCollection::class,
            AiSession::class,
            AiVlmResult::class,
        ];

        foreach ($models as $model) {
            $policyClass = $registry->policyClass($model);
            $contour = $registry->erasureContour($model);
            expect($policyClass)->toBeString()->and($contour)->toBeString();
            $policy = app($policyClass);
            $declaration = $snapshot['erasures'][$contour];
            expect($policy)->toBeInstanceOf(RetentionPolicy::class)
                ->and($policy->model())->toBe($model)
                ->and($declaration['models'])->toContain($model)
                ->and($declaration['policies_present_at_registration'][$model])->toBeTrue()
                ->and(app($declaration['handler']))->toBeInstanceOf(ErasureHandler::class);
        }

        expect(array_values(array_diff($models, array_keys($snapshot['policies']))))->toBe([]);
    });
});
