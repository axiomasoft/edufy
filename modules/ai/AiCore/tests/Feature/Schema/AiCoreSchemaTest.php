<?php

declare(strict_types=1);

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\TchReport;
use AiCore\Tests\Support\ErasureRequests;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\TaskPartitionFixture;
use AiCore\Tests\Support\UserRef;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('creates the seven AiCore wave tables with their database constraints', function (): void {
    foreach ([
        'ai_agents',
        'ai_tasks',
        'ai_task_payloads',
        'ai_lesson_summaries',
        'ai_recommendations',
        'tch_reports',
        'ai_crisis_events',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $constraints = DB::table('pg_constraint')
        ->whereIn('conname', [
            'ai_agents_autonomy_domain',
            'ai_tasks_status_domain',
            'ai_tasks_credit_account_xor',
            'ai_crisis_events_source_xor',
            'ai_crisis_events_review_verdict_domain',
        ])
        ->pluck('conname')
        ->all();

    expect($constraints)->toHaveCount(5);
    expect(Schema::hasColumn('ai_tasks', 'input'))->toBeFalse();
    expect(Schema::hasColumn('ai_tasks', 'output'))->toBeFalse();
    expect(Schema::hasColumn('ai_crisis_events', 'ai_session_id'))->toBeTrue();
    expect(Schema::hasColumn('ai_crisis_events', 'source_type'))->toBeTrue();
    expect(Schema::hasColumn('ai_crisis_events', 'source_id'))->toBeTrue();
    expect(Schema::hasColumn('ai_crisis_events', 'source_ref'))->toBeTrue();
    expect(Schema::hasColumn('ai_crisis_events', 'ai_task_id'))->toBeTrue();
});

it('rolls back and reapplies AiCore migrations up to the protected ControLLM installation', function (): void {
    $path = dirname(__DIR__, 3).'/database/migrations';
    $options = ['--path' => $path, '--realpath' => true, '--force' => true];

    // Module suites have a guarded run database. Only a separate clean install can tear down ControLLM.
    expect(fn () => Artisan::call('migrate:rollback', $options))
        ->toThrow(LogicException::class, 'ControLLM teardown requires the current run-owned disposable clean-install database.');
    expect(Schema::hasTable('ai_publications'))->toBeFalse()
        ->and(Schema::hasTable('ai_human_handoffs'))->toBeFalse()
        ->and(Schema::hasTable('cllm_metering_records'))->toBeTrue();

    expect(Artisan::call('migrate', $options))->toBe(0);
    expect(Schema::hasTable('ai_publications'))->toBeTrue()
        ->and(Schema::hasTable('ai_human_handoffs'))->toBeTrue()
        ->and(Schema::hasTable('ai_tasks'))->toBeTrue();
});

it('creates payload partitions through the horizon command idempotently', function (): void {
    $maintenance = TaskPartitionFixture::maintenance();
    $horizon = now('UTC')->addWeeks(EnsureTaskPartitions::HORIZON_WEEKS);
    $horizonStart = $horizon->copy()->startOfWeek();
    $partition = $maintenance->partitionName(start: $horizonStart->toImmutable());

    expect($maintenance->execute())->toBeGreaterThan(0);
    expect(DB::table('pg_class')->where('relname', $partition)->exists())->toBeTrue();

    $createdAgain = $maintenance->execute();
    expect($createdAgain)->toBe(0);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($horizon): void {
        AiTaskPayload::factory()->create([
            'id' => (string) Str::uuid7(),
            'ai_task_id' => AiTask::factory()->create()->id,
            'input' => ['probe' => true],
            'created_at' => $horizon,
        ]);
    });

    expect(DB::table('ai_task_payloads')->whereDate('created_at', $horizon->toDateString())->exists())->toBeTrue();
});

it('creates a payload partition for a frozen ISO week that is not the wall-clock week', function (): void {
    /** @var ServiceTestCase $this */
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    $maintenance = TaskPartitionFixture::maintenance();
    $weekStart = CarbonImmutable::parse('2026-09-14 00:00:00', 'UTC');
    $partition = $maintenance->partitionName(start: $weekStart);

    expect($maintenance->execute())->toBeGreaterThan(0);
    expect(DB::table('pg_class')->where('relname', $partition)->exists())->toBeTrue();
});

it('rejects a second non-terminal ai_task for the same subject via the partial unique index', function (): void {
    $tenant = app(TenantContext::class);
    $agent = AiAgent::factory()->create(['code' => AgentCode::HomeworkCheck->value]);
    $subjectId = (string) Str::uuid7();

    $tenant->runFor(TenantKey::platform(), fn () => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => AgentCode::HomeworkCheck->value,
        'subject_type' => 'jrn_submissions',
        'subject_id' => $subjectId,
        'status' => AiTaskStatus::Running->value,
    ]));

    expect(fn () => $tenant->runFor(TenantKey::platform(), fn () => DB::transaction(fn () => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => AgentCode::HomeworkCheck->value,
        'subject_type' => 'jrn_submissions',
        'subject_id' => $subjectId,
        'status' => AiTaskStatus::Queued->value,
    ]))))->toThrow(UniqueConstraintViolationException::class);
});

it('rejects ai_tasks rows that charge credits without a credit account', function (): void {
    $agent = AiAgent::factory()->create();

    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => $agent->code,
        'credits_cost' => 1,
        'credit_account_id' => null,
        'status' => AiTaskStatus::Completed->value,
    ])))->toThrow(QueryException::class);
});

it('stores external payment references without a foreign account table or FK', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $accountId = (string) Str::uuid7();
        $task = AiTask::factory()->create(['credit_account_id' => $accountId]);
        expect($task->fresh()->credit_account_id)->toBe($accountId)
            ->and(Schema::hasTable('bil_credit_accounts'))->toBeFalse()
            ->and(Schema::hasTable('jrn_marks'))->toBeFalse();
    });
});

it('keeps task foreign keys inside the AI owner schema', function (): void {
    $targets = collect(DB::select(<<<'SQL'
        SELECT t.relname AS target
        FROM pg_constraint c
        JOIN pg_class t ON t.oid = c.confrelid
        WHERE c.conrelid = 'ai_tasks'::regclass AND c.contype = 'f'
        SQL))->pluck('target')->all();

    expect($targets)->toBe(['ai_agents']);
});

it('indexes the ai_crisis_events review queue and source reference lookup', function (): void {
    $indexes = collect(DB::select("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'ai_crisis_events'"))
        ->pluck('indexdef', 'indexname');

    expect($indexes->keys())->toContain('ai_crisis_events_unreviewed_idx', 'ai_crisis_events_source_ref_idx');
    expect($indexes['ai_crisis_events_unreviewed_idx'])->toContain('WHERE (reviewed_at IS NULL)');
});

it('isolates school-scoped AiCore rows by denormalized school_id', function (): void {
    InteractiveWorld::bind();
    ErasureRequests::bind();
    $schoolA = SchoolRef::create();
    $schoolB = SchoolRef::create();
    $tenant = app(TenantContext::class);
    $student = UserRef::create();
    $agent = AiAgent::factory()->create(['code' => AgentCode::LessonSummary->value]);
    $taskA = $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): string => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => $agent->code,
        'school_id' => $schoolA->id,
    ])->id);
    $taskB = $tenant->runFor(new TenantKey('school', $schoolB->id), fn (): string => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => $agent->code,
        'school_id' => $schoolB->id,
    ])->id);

    $tenant->runFor(new TenantKey('school', $schoolA->id), function () use ($schoolA, $student, $taskA): void {
        AiLessonSummary::factory()->create(['school_id' => $schoolA->id, 'student_id' => $student->id, 'ai_task_id' => $taskA]);
        AiRecommendation::factory()->create(['school_id' => $schoolA->id, 'student_id' => $student->id, 'ai_task_id' => $taskA]);
        TchReport::factory()->create(['school_id' => $schoolA->id]);
    });

    $tenant->runFor(new TenantKey('school', $schoolB->id), function () use ($schoolB, $student, $taskB): void {
        AiLessonSummary::factory()->create(['school_id' => $schoolB->id, 'student_id' => $student->id, 'ai_task_id' => $taskB]);
        AiRecommendation::factory()->create(['school_id' => $schoolB->id, 'student_id' => $student->id, 'ai_task_id' => $taskB]);
        TchReport::factory()->create(['school_id' => $schoolB->id]);
    });

    $tenant->runFor(new TenantKey('school', $schoolA->id), function () use ($taskA, $taskB): void {
        $ids = AiTask::query()->pluck('id')->all();
        expect($ids)->toContain($taskA);
        Assert::assertNotContains($taskB, $ids);
        expect(AiLessonSummary::query()->count())->toBe(1);
        expect(AiRecommendation::query()->count())->toBe(1);
        expect(TchReport::query()->count())->toBe(1);
    });
});

it('marks nullable-school AiCore roots for explicit platform visibility', function (): void {
    foreach ([AiTask::class, AiLessonSummary::class, AiRecommendation::class] as $model) {
        expect((new $model)->allowsPlatformSchoolRows())->toBeTrue();
    }
});
