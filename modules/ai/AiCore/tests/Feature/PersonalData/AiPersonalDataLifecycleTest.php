<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\PersonalData;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Identity\ConsentRequest;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Identity\PrivacyReviewAuthority;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Application\Profile\ConsentExclusionReview;
use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Contracts\KnowledgeAggregate;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Erasure\AiErasureHandler;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Domain\Models\Country;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Platform\Application\Erasure\SubmitErasureRequest;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Infrastructure\Settings\SettingsCatalog;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;
use Tests\TestCase;

final class AiPersonalDataLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private School $schoolA;

    private User $student;

    private Discipline $discipline;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
        $country = Country::query()->create(['code' => 'AI', 'name' => 'Ai personal data']);
        $this->schoolA = School::factory()->create(['country_id' => $country->id]);
        $this->student = User::factory()->create();
        $this->discipline = Discipline::factory()->create();
    }

    public function test_covers_every_aicore_personal_data_model_with_retention_and_erasure_handlers(): void
    {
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
    }

    public function test_tombstones_reviewed_person_level_ai_rows_but_retains_crisis_events_with_legal_basis(): void
    {
        $tenant = app(TenantContext::class);

        KnowledgeMapEntry::factory()->create([
            'student_id' => $this->student->id,
            'discipline_id' => $this->discipline->id,
        ]);
        AiCrisisEvent::factory()->create(['student_id' => $this->student->id]);

        $this->seed([SchoolOrgScopeLevelsSeeder::class, AiAgentsSeeder::class]);
        app(EnsureTaskPartitions::class)->execute();

        $taskId = $tenant->runFor(new TenantKey('school', $this->schoolA->id), function (): string {
            $task = AiTask::factory()->create([
                'agent_id' => AiAgent::query()->where('code', 'homework_check')->firstOrFail()->id,
                'school_id' => $this->schoolA->id,
                'student_id' => $this->student->id,
            ]);
            AiRecommendation::factory()->create([
                'student_id' => $this->student->id,
                'school_id' => $this->schoolA->id,
                'ai_task_id' => $task->id,
            ]);
            AiLessonSummary::factory()->create([
                'student_id' => $this->student->id,
                'school_id' => $this->schoolA->id,
                'ai_task_id' => $task->id,
            ]);

            return $task->id;
        });

        $tenant->runFor(TenantKey::platform(), operation: fn () => AiTaskPayload::factory()->create([
            'ai_task_id' => $taskId,
            'student_id' => $this->student->id,
            'input' => ['answer' => 'private'],
        ]));

        $reviewer = User::factory()->create();
        $authority = \Mockery::mock(PrivacyReviewAuthority::class);
        $authority->shouldReceive('authorize')->andReturn('platform_moderator');
        app()->instance(PrivacyReviewAuthority::class, $authority);
        $tenant->runFor(TenantKey::platform(), function () use ($reviewer): void {
            app(SubmitErasureRequest::class)->execute($this->student->id, $reviewer->id);
            $review = app(ConsentExclusionReview::class);
            foreach ($review->pending($this->student->id, $reviewer->id) as $target) {
                $review->resolve($this->student->id, $target['episode_id'], $target['target_type'], $target['target_id'],
                    $reviewer->id, 'tombstone', 'Approved privacy request', $target['school_id']);
            }
        });

        $report = $tenant->runFor(TenantKey::platform(),
            operation: fn () => app(AiErasureHandler::class)->erase(subjectUserId: $this->student->id),
        );

        expect(KnowledgeMapEntry::query()->where('student_id', $this->student->id)->whereNotNull('tombstoned_at')->count())->toBe(1);

        $tenant->runFor(new TenantKey('school', $this->schoolA->id), function (): void {
            expect(AiRecommendation::query()->where('student_id', $this->student->id)->whereNotNull('tombstoned_at')->count())->toBe(1)
                ->and(AiLessonSummary::query()->where('student_id', $this->student->id)->whereNotNull('tombstoned_at')->count())->toBe(1);
        });

        expect(AiCrisisEvent::query()->where('student_id', $this->student->id)->count())->toBe(1)
            ->and($report->counts['crisis_events_retained'])->toBeGreaterThanOrEqual(1)
            ->and($report->retentionBasis)->toContain('кризис');
    }

    public function test_blocks_new_knowledge_map_rows_after_ai_behavior_analysis_consent_revocation_but_keeps_old_rows(): void
    {
        $parent = User::factory()->create();
        ParentLink::query()->create([
            'parent_id' => $parent->id,
            'student_id' => $this->student->id,
            'relation' => 'parent',
            'is_primary' => true,
        ]);
        $tenant = app(TenantContext::class);

        $tenant->runFor(TenantKey::platform(), operation: function () use ($parent): void {
            app(ConsentService::class)->grant(new ConsentRequest(
                actorId: $parent->id,
                studentId: $this->student->id,
                type: ConsentRevocationHandler::CONSENT_TYPE,
                scope: ConsentScope::Platform,
                schoolId: null,
                policyVersion: 'v1',
            ));
        });

        $existing = app(UpdateKnowledgeMap::class)->applyRunResult(
            studentId: $this->student->id,
            disciplineId: $this->discipline->id,
            delta: new KnowledgeRunDelta(topic: 'fractions', subtopic: null, mastery: 0.4),
        );

        $tenant->runFor(TenantKey::platform(), operation: function () use ($parent): void {
            app(ConsentService::class)->revoke(new ConsentRequest(
                actorId: $parent->id,
                studentId: $this->student->id,
                type: ConsentRevocationHandler::CONSENT_TYPE,
                scope: ConsentScope::Platform,
                schoolId: null,
                policyVersion: 'v1',
            ));
        });

        expect(fn () => app(UpdateKnowledgeMap::class)->applyRunResult(
            studentId: $this->student->id,
            disciplineId: $this->discipline->id,
            delta: new KnowledgeRunDelta(topic: 'decimals', subtopic: null, mastery: 0.2),
        ))->toThrow(ValidationException::class);

        expect(KnowledgeMapEntry::query()->whereKey($existing->id)->exists())->toBeTrue()
            ->and(KnowledgeMapEntry::query()->where('student_id', $this->student->id)->count())->toBe(1);
    }

    public function test_returns_cross_school_aggregate_only_without_per_topic_rows(): void
    {
        KnowledgeMapEntry::factory()->create([
            'student_id' => $this->student->id,
            'discipline_id' => $this->discipline->id,
            'topic' => 'algebra',
            'mastery' => 0.8,
            'sessions_count' => 3,
            'error_count' => 1,
        ]);
        $otherDiscipline = Discipline::factory()->create();
        KnowledgeMapEntry::factory()->create([
            'student_id' => $this->student->id,
            'discipline_id' => $otherDiscipline->id,
            'topic' => 'geometry',
            'mastery' => 0.6,
            'sessions_count' => 2,
            'error_count' => 0,
        ]);

        $aggregate = app(ReadKnowledgeAggregate::class)->forStudent(studentId: $this->student->id);

        expect($aggregate)->toBeInstanceOf(KnowledgeAggregate::class)
            ->and($aggregate->topicCount)->toBe(2)
            ->and($aggregate->disciplineCount)->toBe(2)
            ->and($aggregate->totalSessions)->toBe(5)
            ->and($aggregate->averageMastery)->toBe(0.7);

        $reflection = new \ReflectionClass(ReadKnowledgeAggregate::class);
        expect($reflection->hasMethod('forStudent'))->toBeTrue();
        foreach ($reflection->getMethods() as $method) {
            expect($method->getName())->not->toContain('topic');
        }
    }

    public function test_rejects_zero_retention_days_for_new_privacy_ai_task_settings(): void
    {
        $settings = app(SettingsPort::class);
        $catalog = app(SettingsCatalog::class);
        $tenant = app(TenantContext::class);

        $tenant->runFor(TenantKey::platform(), operation: function () use ($settings, $catalog): void {
            foreach (['privacy.ai_task_retention_days', 'privacy.ai_prescreen_retention_days'] as $key) {
                $definition = $catalog->definition(key: $key);
                expect($definition->constraints['min'] ?? null)->toBe(1);

                expect(fn () => $settings->put(key: $key, level: 'platform', scopeId: null, value: 0))
                    ->toThrow(ValidationException::class);
            }
        });
    }
}
