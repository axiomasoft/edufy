<?php

declare(strict_types=1);

require_once __DIR__.'/../Lifecycle/support.php';

use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Contracts\KnowledgeAggregate;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Erasure\AiErasureHandler;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use Database\Seeders\SetDefinitionsSeeder;
use Government\Domain\Models\Country;
use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Infrastructure\Settings\SettingsCatalog;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $country = Country::query()->create(['code' => 'AI', 'name' => 'Ai personal data']);
    $this->schoolA = School::factory()->create(['country_id' => $country->id]);
    $this->schoolB = School::factory()->create(['country_id' => $country->id]);
    $this->student = User::factory()->create();
    $this->discipline = Discipline::factory()->create();
});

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
});

it('erases person-level ai rows but retains crisis events with legal basis', function (): void {
    $tenant = app(TenantContext::class);

    KnowledgeMapEntry::factory()->create([
        'student_id' => $this->student->id,
        'discipline_id' => $this->discipline->id,
    ]);
    AiCrisisEvent::factory()->create(['student_id' => $this->student->id]);

    seedAiTaskLifecycle();

    $taskId = $tenant->runForSchool(schoolId: $this->schoolA->id, operation: function (): string {
        $task = aiCreateTask(schoolId: $this->schoolA->id, attributes: [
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

    $tenant->runPlatform(operation: fn () => AiTaskPayload::factory()->create([
        'ai_task_id' => $taskId,
        'student_id' => $this->student->id,
        'input' => ['answer' => 'private'],
    ]));

    $report = $tenant->runPlatform(
        operation: fn () => app(AiErasureHandler::class)->erase(subjectUserId: $this->student->id),
    );

    expect(KnowledgeMapEntry::query()->where('student_id', $this->student->id)->count())->toBe(0);

    $tenant->runForSchool(schoolId: $this->schoolA->id, operation: function (): void {
        expect(AiRecommendation::query()->where('student_id', $this->student->id)->count())->toBe(0)
            ->and(AiLessonSummary::query()->where('student_id', $this->student->id)->count())->toBe(0);
    });

    expect(AiCrisisEvent::query()->where('student_id', $this->student->id)->count())->toBe(1)
        ->and($report->counts['crisis_events_retained'])->toBeGreaterThanOrEqual(1)
        ->and($report->retentionBasis)->toContain('кризис');
});

it('blocks new knowledge map rows after ai_behavior_analysis consent revocation but keeps old rows', function (): void {
    $parent = User::factory()->create();
    ParentLink::query()->create([
        'parent_id' => $parent->id,
        'student_id' => $this->student->id,
        'relation' => 'parent',
        'is_primary' => true,
    ]);
    $tenant = app(TenantContext::class);

    $tenant->runPlatform(operation: function () use ($parent): void {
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

    $tenant->runPlatform(operation: function () use ($parent): void {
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
});

it('returns cross-school aggregate only without per-topic rows', function (): void {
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

    $reflection = new ReflectionClass(ReadKnowledgeAggregate::class);
    expect($reflection->hasMethod('forStudent'))->toBeTrue();
    foreach ($reflection->getMethods() as $method) {
        expect($method->getName())->not->toContain('topic');
    }
});

it('rejects zero retention days for new privacy ai task settings', function (): void {
    $settings = app(SettingsPort::class);
    $catalog = app(SettingsCatalog::class);
    $tenant = app(TenantContext::class);

    $tenant->runPlatform(operation: function () use ($settings, $catalog): void {
        foreach (['privacy.ai_task_retention_days', 'privacy.ai_prescreen_retention_days'] as $key) {
            $definition = $catalog->definition(key: $key);
            expect($definition->constraints['min'] ?? null)->toBe(1);

            expect(fn () => $settings->put(key: $key, level: 'platform', scopeId: null, value: 0))
                ->toThrow(ValidationException::class);
        }
    });
});
