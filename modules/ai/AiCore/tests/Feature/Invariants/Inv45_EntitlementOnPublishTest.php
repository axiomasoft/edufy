<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Detectors\PublishedWithoutEntitlementDetector;
use AiCore\Infrastructure\Unavailable\CommerceEntitlementPort;
use AiCore\Tests\Support\CommerceEntitlements;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedDatabase::class)->group('AiCoreInvariants');
beforeEach(fn () => seedAiDurableLifecycle());
afterEach(fn () => app(TenantContext::class)->clear());

/** Native publications injected for invariant inspection; owner entitlement facts remain separate. */
function entitlementAuditRows(string $schoolId): array
{
    return aiInSchool($schoolId, function () use ($schoolId): array {
        $student = UserRef::create()->id;
        $summaryTask = aiCreateTask($schoolId, ['student_id' => $student, 'agent_code' => AgentCode::LessonSummary->value]);
        $recommendationTask = aiCreateTask($schoolId, ['student_id' => $student, 'agent_code' => AgentCode::Recommendations->value]);
        $recommendation = AiRecommendation::factory()->create(['student_id' => $student, 'school_id' => $schoolId,
            'ai_task_id' => $recommendationTask->id, 'status' => RecommendationStatus::Published, 'published_at' => now()]);
        $summary = AiLessonSummary::factory()->create(['student_id' => $student, 'school_id' => $schoolId,
            'ai_task_id' => $summaryTask->id, 'visibility_status' => SummaryVisibility::Published, 'published_at' => now()]);

        return [$recommendation->id, $summary->id];
    });
}

it('returns a clean result for an empty explicit native school', function (): void {
    $school = aiLifecycleSchool();
    aiInSchool($school->id, function (): void {
        $detector = app(PublishedWithoutEntitlementDetector::class);
        expect($detector->recommendationIds())->toBe([])->and($detector->lessonSummaryIds())->toBe([]);
    });
});

it('reads the current Commerce grant for populated publications without substituting local defaults', function (): void {
    $school = aiLifecycleSchool();
    [$recommendation, $summary] = entitlementAuditRows($school->id);
    $facts = app(CommerceEntitlements::class);
    aiInSchool($school->id, function () use ($school, $recommendation, $summary, $facts): void {
        $detector = new PublishedWithoutEntitlementDetector(entitlements: $facts);
        expect(AiRecommendation::query()->count())->toBe(1)->and(AiLessonSummary::query()->count())->toBe(1)
            ->and($detector->recommendationIds())->toBe([])->and($detector->lessonSummaryIds())->toBe([]);
        $facts->disable(schoolId: $school->id, agentCode: 'recommendations');
        $facts->disable(schoolId: $school->id, agentCode: 'lesson_summary');
        expect($detector->recommendationIds())->toBe([$recommendation])->and($detector->lessonSummaryIds())->toBe([$summary]);
        AiAgent::query()->whereIn('code', ['recommendations', 'lesson_summary'])->update(['default_enabled' => false]);
        $facts->enable(schoolId: $school->id, agentCode: 'recommendations');
        $facts->enable(schoolId: $school->id, agentCode: 'lesson_summary');
        expect($detector->recommendationIds())->toBe([])->and($detector->lessonSummaryIds())->toBe([]);
    });
});

it('refuses an unanswered owner instead of returning a falsely clean audit', function (): void {
    $school = aiLifecycleSchool();
    entitlementAuditRows($school->id);
    aiInSchool($school->id, function (): void {
        $detector = new PublishedWithoutEntitlementDetector(entitlements: new CommerceEntitlementPort);
        expect(fn () => $detector->recommendationIds())->toThrow(CapabilityUnavailable::class, 'wire_not_configured')
            ->and(fn () => $detector->lessonSummaryIds())->toThrow(CapabilityUnavailable::class, 'wire_not_configured');
        expect(AiRecommendation::query()->count())->toBe(1)->and(AiLessonSummary::query()->count())->toBe(1);
    });
});

it('rejects current owner denial before task or intent admission', function (): void {
    $school = aiLifecycleSchool();
    app(CommerceEntitlements::class)->disable(schoolId: $school->id, agentCode: AgentCode::HomeworkCheck->value);
    expect(fn () => aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::HomeworkCheck->value, subjectType: 'jrn_submissions')))
        ->toThrow(ValidationException::class);
    aiInSchool($school->id, fn () => expect(AiTask::query()->count())->toBe(0)
        ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(0));
});

it('audits populated native school slices independently', function (): void {
    $a = aiLifecycleSchool();
    $b = aiLifecycleSchool();
    [$recommendationA, $summaryA] = entitlementAuditRows($a->id);
    entitlementAuditRows($b->id);
    $facts = app(CommerceEntitlements::class);
    $facts->disable(schoolId: $a->id, agentCode: 'recommendations');
    $facts->disable(schoolId: $a->id, agentCode: 'lesson_summary');
    aiInSchool($a->id, fn () => expect(app(PublishedWithoutEntitlementDetector::class)->recommendationIds())->toBe([$recommendationA])
        ->and(app(PublishedWithoutEntitlementDetector::class)->lessonSummaryIds())->toBe([$summaryA]));
    aiInSchool($b->id, fn () => expect(app(PublishedWithoutEntitlementDetector::class)->recommendationIds())->toBe([])
        ->and(app(PublishedWithoutEntitlementDetector::class)->lessonSummaryIds())->toBe([]));
});
