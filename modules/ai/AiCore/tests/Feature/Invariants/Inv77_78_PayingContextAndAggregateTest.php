<?php

declare(strict_types=1);

use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Contracts\KnowledgeAggregate;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\Discipline;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 77/78', function (): void {
    it('inv 78 detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(CreditAccountXorViolationDetector::class)->taskIds()))->toBe([]);
    });

    it('inv 78 rejects paid runs without credit_account_id through the schema CHECK', function (): void {
        $agent = aiAgent(code: AgentCode::LessonSummary->value);

        expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => $agent->code,
            'credits_cost' => 2,
            'credit_account_id' => null,
            'status' => AiTaskStatus::Completed->value,
        ])))->toThrow(QueryException::class);
    });

    it('inv 77 returns cross-school aggregate only without per-topic rows', function (): void {
        $studentId = User::factory()->create()->id;
        $disciplineA = Discipline::factory()->create();
        $disciplineB = Discipline::factory()->create();

        KnowledgeMapEntry::factory()->create([
            'student_id' => $studentId,
            'discipline_id' => $disciplineA->id,
            'topic' => 'algebra',
            'mastery' => 0.8,
            'sessions_count' => 3,
            'error_count' => 1,
        ]);
        KnowledgeMapEntry::factory()->create([
            'student_id' => $studentId,
            'discipline_id' => $disciplineB->id,
            'topic' => 'geometry',
            'mastery' => 0.6,
            'sessions_count' => 2,
            'error_count' => 0,
        ]);

        $aggregate = app(ReadKnowledgeAggregate::class)->forStudent(studentId: $studentId);

        expect($aggregate)->toBeInstanceOf(KnowledgeAggregate::class)
            ->and($aggregate->topicCount)->toBe(2)
            ->and($aggregate->averageMastery)->toBe(0.7);

        $reflection = new ReflectionClass(ReadKnowledgeAggregate::class);
        foreach ($reflection->getMethods() as $method) {
            expect($method->getName())->not->toContain('topic');
        }
    });
});
