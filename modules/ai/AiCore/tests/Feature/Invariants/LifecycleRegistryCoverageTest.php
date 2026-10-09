<?php

declare(strict_types=1);

use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Domain\Detectors\UncoveredPersonalDataDetector;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants D53 lifecycle registry', function (): void {
    it('covers every AiCore personal-data model with retention and erasure handlers', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        $models = [
            KnowledgeMapEntry::class,
            AiRecommendation::class,
            AiLessonSummary::class,
            AiCrisisEvent::class,
            AiTaskPayload::class,
        ];

        foreach ($models as $model) {
            expect($registry->policyFor(model: $model)->model())->toBe($model)
                ->and($registry->erasureFor(model: $model))->toBeInstanceOf(ErasureHandler::class);
        }

        expect(aiRunDetector(fn () => app(UncoveredPersonalDataDetector::class)->models(models: $models)))->toBe([]);
    });
});
