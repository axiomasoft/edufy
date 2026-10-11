<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Infrastructure\Detectors\PublishedWithoutEntitlementDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 45', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(PublishedWithoutEntitlementDetector::class)->recommendationIds()))->toBe([])
            ->and(aiRunDetector(fn () => app(PublishedWithoutEntitlementDetector::class)->lessonSummaryIds()))->toBe([]);
    });

    it('detector returns published premium rows when the agent is globally disabled', function (): void {
        $school = aiLifecycleSchool();
        $summaryTaskId = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::LessonSummary->value,
        ])->id;
        $recommendationTaskId = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::Recommendations->value,
        ])->id;

        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            AiAgent::query()->where('code', 'recommendations')->update(['default_enabled' => false]);
            AiAgent::query()->where('code', 'lesson_summary')->update(['is_active' => false]);
        });

        $recommendationId = aiInSchool(schoolId: $school->id, operation: fn (): string => (string) AiRecommendation::factory()->create([
            'school_id' => $school->id,
            'ai_task_id' => $recommendationTaskId,
            'status' => RecommendationStatus::Published->value,
            'published_at' => now(),
        ])->id);
        $summaryId = aiInSchool(schoolId: $school->id, operation: fn (): string => (string) AiLessonSummary::factory()->create([
            'school_id' => $school->id,
            'ai_task_id' => $summaryTaskId,
            'visibility_status' => SummaryVisibility::Published->value,
            'published_at' => now(),
        ])->id);

        expect(aiRunDetector(fn () => app(PublishedWithoutEntitlementDetector::class)->recommendationIds()))->toBe([$recommendationId])
            ->and(aiRunDetector(fn () => app(PublishedWithoutEntitlementDetector::class)->lessonSummaryIds()))->toBe([$summaryId]);
    });

    it('rejects starting a disabled agent before publication can occur', function (): void {
        $school = aiLifecycleSchool();
        app(TenantContext::class)->runFor(TenantKey::platform(),
            fn () => AiAgent::query()->where('code', AgentCode::HomeworkCheck->value)->update(['default_enabled' => false]),
        );

        expect(fn () => aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            subjectId: (string) str()->uuid7(),
        )))->toThrow(ValidationException::class);
    });
});
