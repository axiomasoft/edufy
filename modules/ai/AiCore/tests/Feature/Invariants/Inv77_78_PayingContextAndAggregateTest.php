<?php

declare(strict_types=1);

use AiCore\Application\Profile\ReadKnowledgeAggregate;
use AiCore\Contracts\KnowledgeAggregate;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 77/78', function (): void {
    it('inv 78 detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(CreditAccountXorViolationDetector::class)->taskIds()))->toBe([]);
    });

    it('inv 78 rejects paid runs without either an account or durable reservation through the schema CHECK', function (): void {
        $agent = aiAgent(code: AgentCode::LessonSummary->value);

        expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DB::transaction(fn () => AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => $agent->code,
            'credits_cost' => 2,
            'credit_account_id' => null,
            'reservation_id' => null,
            'status' => AiTaskStatus::Completed->value,
        ]))))->toThrow(QueryException::class);
    });

    it('inv 77 returns cross-school aggregate only without per-topic rows', function (): void {
        $studentId = UserRef::create()->id;
        $disciplineA = (string) Str::uuid7();
        $disciplineB = (string) Str::uuid7();
        $schoolA = aiLifecycleSchool();
        $schoolB = aiLifecycleSchool();

        aiInSchool($schoolA->id, fn () => KnowledgeMapEntry::factory()->create([
            'student_id' => $studentId,
            'source_school_id' => $schoolA->id,
            'discipline_id' => $disciplineA,
            'topic' => 'algebra',
            'mastery' => 0.8,
            'sessions_count' => 3,
            'error_count' => 1,
        ]));
        aiInSchool($schoolB->id, fn () => KnowledgeMapEntry::factory()->create([
            'student_id' => $studentId,
            'source_school_id' => $schoolB->id,
            'discipline_id' => $disciplineB,
            'topic' => 'geometry',
            'mastery' => 0.6,
            'sessions_count' => 2,
            'error_count' => 0,
        ]));

        // An unrelated person's facts must not enter this person's aggregate.
        aiInSchool($schoolB->id, fn () => KnowledgeMapEntry::factory()->create([
            'student_id' => UserRef::create()->id, 'source_school_id' => $schoolB->id,
            'discipline_id' => (string) Str::uuid7(), 'topic' => 'unrelated', 'mastery' => 1.0,
        ]));

        $aggregate = app(ReadKnowledgeAggregate::class)->forStudent(studentId: $studentId);

        expect($aggregate)->toBeInstanceOf(KnowledgeAggregate::class)
            ->and($aggregate->topicCount)->toBe(2)
            ->and($aggregate->averageMastery)->toBe(0.7)
            ->and($aggregate->disciplineCount)->toBe(2)
            ->and(KnowledgeMapEntry::query()->where('student_id', $studentId)->pluck('source_school_id')->unique()->sort()->values()->all())
            ->toBe(collect([$schoolA->id, $schoolB->id])->sort()->values()->all());

        $reflection = new ReflectionClass(ReadKnowledgeAggregate::class);
        foreach ($reflection->getMethods() as $method) {
            expect($method->getName())->not->toContain('topic');
        }
        expect(method_exists(ReadKnowledgeAggregate::class, 'topicsForStudent'))->toBeFalse()
            ->and(method_exists(ReadKnowledgeAggregate::class, 'topicRows'))->toBeFalse()
            ->and($aggregate->totalSessions)->toBe(5)->and($aggregate->totalErrors)->toBe(1);
    });
});
