<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Infrastructure\Detectors\PublishedWithoutEntitlementDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 45', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => app(PublishedWithoutEntitlementDetector::class)->recommendationIds()))->toBe([]);
    });

    it('detector returns published premium rows when entitlement is disabled', function (): void {
        require_once base_path('modules/ai/AiCore/tests/Feature/Invariants/../Lifecycle/support.php');
        seedAiTaskLifecycle();
        $school = aiLifecycleSchool();
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiAgent::query()->where('code', 'recommendations')->update(['default_enabled' => false]));
        $taskId = aiCreateTask(schoolId: $school->id, attributes: ['agent_code' => AgentCode::Recommendations->value])->id;
        $id = aiInSchool(schoolId: $school->id, operation: fn () => (string) AiRecommendation::factory()->create([
            'school_id' => $school->id,
            'ai_task_id' => $taskId,
            'status' => RecommendationStatus::Published->value,
            'published_at' => now(),
        ])->id);
        expect(aiRunDetector(fn () => app(PublishedWithoutEntitlementDetector::class)->recommendationIds()))->toBe([$id]);
    });

    it('rejects starting a disabled agent before publication can occur', function (): void {
        require_once base_path('modules/ai/AiCore/tests/Feature/Invariants/../Lifecycle/support.php');
        seedAiTaskLifecycle();
        $school = aiLifecycleSchool();
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiAgent::query()->where('code', AgentCode::HomeworkCheck->value)->update(['default_enabled' => false]));
        expect(fn () => aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            subjectId: (string) Str::uuid7(),
        )))->toThrow(ValidationException::class);
    });
});
